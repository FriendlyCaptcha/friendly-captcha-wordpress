<?php

use FriendlyCaptcha\SDK\{Client, ClientConfig};

// Longer v1 solutions are truncated to this before they are sent. It's above the API's request body limit, so the
// API still answers them as invalid. Truncating keeps the upload short enough to finish before the timeout. The SDK
// does the same for v2.
const FRCAPTCHA_V1_MAX_SOLUTION_LENGTH = 2 * 1024 * 1024;

// WordPress refuses external requests when WP_HTTP_BLOCK_EXTERNAL is set and the host isn't in WP_ACCESSIBLE_HOSTS.
function frcaptcha_get_blocked_host($response, $url)
{
    if (is_wp_error($response) && $response->get_error_code() === 'http_request_not_executed') {
        return wp_parse_url($url, PHP_URL_HOST);
    }
    return null;
}

function frcaptcha_alert_if_request_blocked($response, $url)
{
    $blocked_host = frcaptcha_get_blocked_host($response, $url);
    if ($blocked_host) {
        FriendlyCaptcha_Plugin::$instance->show_verification_failed_alert($response->get_error_message(), $blocked_host);
    }
}

function frcaptcha_verify_captcha_solution($solution, $sitekey, $api_key, $integration = null)
{
    if (FriendlyCaptcha_Plugin::$instance->get_enable_v2()) {
        $frcSdk = 'friendly-captcha-wordpress@' . FriendlyCaptcha_Plugin::$version;
        if ($integration) {
            $frcSdk = $frcSdk . "; " . $integration;
        }

        return frcaptcha_v2_verify_captcha_solution($solution, $sitekey, $api_key, $frcSdk);
    } else {
        return frcaptcha_v1_verify_captcha_solution($solution, $sitekey, $api_key);
    }
}

function frcaptcha_v1_verify_captcha_solution($solution, $sitekey, $api_key)
{
    if (is_string($solution) && strlen($solution) > FRCAPTCHA_V1_MAX_SOLUTION_LENGTH) {
        $solution = substr($solution, 0, FRCAPTCHA_V1_MAX_SOLUTION_LENGTH);
    }

    $endpoint = 'https://api.friendlycaptcha.com/api/v1/siteverify';
    if (FriendlyCaptcha_Plugin::$instance->get_eu_puzzle_endpoint_active()) {
        $endpoint = 'https://eu-api.friendlycaptcha.eu/api/v1/siteverify';
    }

    $request_body = array(
        'secret' => $api_key,
        'sitekey' => $sitekey,
        'solution' => $solution,
    );

    $request = array(
        'body' => $request_body,
    );

    $response = wp_remote_post(esc_url_raw($endpoint), $request);
    frcaptcha_alert_if_request_blocked($response, $endpoint);
    $status = wp_remote_retrieve_response_code($response);

    // Useful for debugging
    // $body = json_encode($request_body);
    // trigger_error($body);

    $raw_response_body = wp_remote_retrieve_body($response);
    $response_body = json_decode($raw_response_body, true);

    if (200 != $status) {
        if (WP_DEBUG) {
            frcaptcha_log_remote_request($endpoint, $response);
        }

        // Only alert admins on config errors (4xx); skip transient 5xx/network.
        if ($status >= 400 && $status < 500) {
            FriendlyCaptcha_Plugin::$instance->show_verification_failed_alert($raw_response_body);
        }

        // Fail open (intentional): if the request is non-200 we can not verify the response,
        // so we accept it rather than lock legitimate users out of every protected form.
        // Either the user's credentials are wrong (e.g. wrong sitekey, api key) or the friendly
        // captcha servers are unresponsive.

        return array(
            "success" => true,
            "status" => $status,
            "error_codes" => array()
        );
    }

    $success = isset($response_body['success'])
        ? $response_body['success']
        : false;

    $errorCodes = isset($response_body['errors'])
        ? $response_body['errors']
        : array();

    // Useful for debugging with customers
    if (!$success && WP_DEBUG) {
        frcaptcha_log_unsuccessful_verification($request_body, $response_body);
    }

    return array(
        "success" => $success,
        "status" => $status,
        "error_codes" => $errorCodes
    );
}

function frcaptcha_v2_remote_post($url, $headers, $body, $connect_timeout, $timeout)
{
    $response = wp_remote_post($url, array(
        'headers' => $headers,
        'body' => $body,
        'timeout' => $timeout,
        // Following a redirect would resend the API key header to the redirect target.
        'redirection' => 0,
    ));

    if (is_wp_error($response)) {
        frcaptcha_alert_if_request_blocked($response, $url);
        return null;
    }

    return array(
        'status' => wp_remote_retrieve_response_code($response),
        'body' => wp_remote_retrieve_body($response),
    );
}

function frcaptcha_v2_verify_captcha_solution($solution, $sitekey, $api_key, $frcSdk)
{
    $config = new ClientConfig();
    $config->setAPIKey($api_key)->setSitekey($sitekey)->setSDKTrailer($frcSdk);
    if (FriendlyCaptcha_Plugin::$instance->get_eu_puzzle_endpoint_active()) {
        $config->setApiEndpoint("eu");
    }
    // Send the request with the WordPress HTTP API so it uses the proxy configured in WordPress.
    $config->setRequestFunction('frcaptcha_v2_remote_post');

    $captchaClient = new Client($config);

    $result = $captchaClient->verifyCaptchaResponse($solution);

    if (!$result->wasAbleToVerify()) {
        if (WP_DEBUG) {
            $responseError = $result->getResponseError();
            frcaptcha_v2_log_verify_response(
                $config->apiEndpoint ?: "global",
                $result->status,
                $responseError ? $responseError->error_code : $result->getErrorCode()
            );
        }

        // Only alert admins on config errors; skip transient request/decode errors.
        if ($result->isClientError()) {
            $raw_response = json_encode($result->response);
            FriendlyCaptcha_Plugin::$instance->show_verification_failed_alert($raw_response);
        }

        // Fail open (intentional): when we can not verify the response we accept it rather
        // than lock legitimate users out of every protected form.
        // Either the user's credentials are wrong (e.g. wrong sitekey, api key) or the friendly
        // captcha servers are unresponsive.

        return array(
            "success" => true,
            "status" => $result->status,
            "error_codes" => array()
        );
    }

    // Useful for debugging with customers
    if (!$result->shouldAccept() && WP_DEBUG) {
        frcaptcha_log_unsuccessful_verification($solution, $result->response);
    }

    $errorCodes = $result->getErrorCode() ? [$result->getErrorCode()] : [];
    return array(
        "success" => $result->shouldAccept(),
        "status" => $result->status,
        "error_codes" => $errorCodes
    );
}

function frcaptcha_verify_auth_info($sitekey, $api_key)
{
    $endpoint = 'https://eu-api.friendlycaptcha.eu/api/v1/authInfo';

    $request_body = array(
        'secret' => $api_key,
        'sitekey' => $sitekey,
    );

    $request = array(
        'body' => $request_body,
    );

    $response = wp_remote_post(esc_url_raw($endpoint), $request);

    $blocked_host = frcaptcha_get_blocked_host($response, $endpoint);
    if ($blocked_host) {
        return array(
            'success' => false,
            'message' => sprintf('WordPress blocked the request to %1$s, so your sitekey and API key couldn\'t be checked. Add %1$s to WP_ACCESSIBLE_HOSTS in wp-config.php.', $blocked_host)
        );
    }

    $status = wp_remote_retrieve_response_code($response);
    if ($status >= 500) {
        if (WP_DEBUG) {
            frcaptcha_log_remote_request($endpoint, $response);
        }

        return array(
            'success' => true
        );
    }

    // Useful for debugging
    // $body = json_encode($request_body);
    // trigger_error($body);

    $raw_response_body = wp_remote_retrieve_body($response);
    $response_body = json_decode($raw_response_body, true);

    $success = isset($response_body['success'])
        ? $response_body['success']
        : false;

    $errorCodes = isset($response_body['errors'])
        ? $response_body['errors']
        : array();

    if ($success) {
        return array(
            'success' => true
        );
    }

    $message = 'Unknown error. Please check your sitekey and API key.';
    if (count($errorCodes) > 0) {
        $errorCode = $errorCodes[0];
        switch ($errorCode) {
            case 'sitekey_missing':
            case 'sitekey_invalid':
                $message = 'Invalid sitekey. Please get a valid sitekey from the Friendly Captcha dashboard.';
                break;
            case 'sitekey_account_mismatch':
                $message = 'Sitekey and API key do not belong to the same Friendly Captcha account.';
                break;
            case 'secret_missing':
            case 'secret_invalid':
                $message = 'Invalid API key. Please get a valid API key from the Friendly Captcha dashboard.';
                break;
        }
    }

    return array(
        'success' => false,
        'message' => $message
    );
}
