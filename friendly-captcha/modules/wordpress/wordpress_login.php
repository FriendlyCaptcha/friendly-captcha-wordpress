<?php

add_action('login_form', 'frcaptcha_wp_login_show_widget', 10, 0);

function frcaptcha_wp_login_show_widget()
{
    $plugin = FriendlyCaptcha_Plugin::$instance;
    if (!$plugin->is_configured()) {
        return;
    }

    echo frcaptcha_generate_widget_tag_from_plugin($plugin);

    // it just slightly overflows..
    echo "<style>.frc-captcha {max-width:100%; margin-bottom: 1em}</style>";

    frcaptcha_enqueue_widget_scripts();
    frcaptcha_enqueue_wordfence_login_script();
}

// Also used by the WooCommerce login form, which Wordfence checks over ajax the same way.
function frcaptcha_enqueue_wordfence_login_script()
{
    if (!defined('WORDFENCE_LS_VERSION')) {
        return;
    }

    wp_enqueue_script(
        'frcaptcha_wp-login-wordfence',
        plugin_dir_url(__FILE__) . 'wordfence.js',
        array('jquery', 'friendly-captcha-widget-module', 'friendly-captcha-widget-fallback'),
        FriendlyCaptcha_Plugin::$version,
        true
    );
}

// How long a solution from a login with the correct password can be reused by the next request, see frcaptcha_login_solution_passed.
const FRCAPTCHA_LOGIN_REUSE_TTL = 300;

add_filter('wp_authenticate_user', 'frcaptcha_wp_login_validate', 20, 2);
// After core checks the password (priority 20) and before Wordfence 2FA (priority 25).
add_filter('authenticate', 'frcaptcha_wp_login_remember_solution', 21, 1);

function frcaptcha_wp_login_validate($user, $password)
{
    if ($user instanceof WP_Error) {
        return $user;
    }

    // When 2FA is configured using Wordfence before 9.0.0, the filter is run twice. We want to skip the second run.
    // Wordfence 9.0.0 dropped this constant without a replacement, see frcaptcha_login_solution_passed.
    // See https://github.com/wordpress-premium/wordfence/blob/master/modules/login-security/classes/controller/wordfencels.php#L568
    $is2FA = (defined('WORDFENCE_LS_AUTHENTICATION_CHECK') && WORDFENCE_LS_AUTHENTICATION_CHECK);
    if ($is2FA) {
        return $user;
    }

    $plugin = FriendlyCaptcha_Plugin::$instance;
    if (!$plugin->is_configured()) {
        return $user;
    }

    $errorPrefix = '<strong>' . __('Error', 'wp-captcha') . '</strong> : ';
    if (empty($_POST)) {
        return new WP_Error("frcaptcha-empty-error", $errorPrefix . FriendlyCaptcha_Plugin::default_error_user_message() . __(" (empty body)", "frcaptcha"));
    }

    $solution = frcaptcha_get_sanitized_frcaptcha_solution_from_post();

    if (empty($solution)) {
        return new WP_Error("frcaptcha-empty-error", $errorPrefix . FriendlyCaptcha_Plugin::default_error_user_message() . __(" (captcha missing)", "frcaptcha"));
    }

    if (frcaptcha_login_solution_passed($solution, $user)) {
        return $user;
    }

    $verification = frcaptcha_verify_captcha_solution($solution, $plugin->get_sitekey(), $plugin->get_api_key());

    if (!$verification["success"]) {
        return new WP_Error("frcaptcha-solution-error", $errorPrefix . FriendlyCaptcha_Plugin::default_error_user_message());
    }

    $passed = &frcaptcha_login_solutions_passed_in_request();
    $passed[frcaptcha_login_solution_key($solution)] = array('user_id' => (int) $user->ID, 'verified' => true);

    return $user;
}

/**
 * Wordfence 9.0.0 and later authenticate several times per login with the same solution, and the
 * siteverify API rejects every repeat as response_duplicate. An admin-ajax preflight
 * (action=wordfence_ls_authenticate) is followed by the real wp-login.php POST. When the 2FA code is
 * typed after the password, Wordfence also authenticates again within each request with the code
 * split off.
 *
 * A solution that passed in this request passes again for the same user in this request. If it was
 * verified in this request and WordPress also accepted the user's password, it passes for that user
 * in one later request. A solution used with a wrong password never becomes reusable, and each
 * verification carries over to one request only, so a single solution can't be used for repeated
 * password or 2FA code guesses. Only a hash of the solution is stored so that a SQL injection
 * elsewhere on the site cannot yield a reusable solution.
 */
function frcaptcha_login_solution_passed($solution, $user)
{
    $key = frcaptcha_login_solution_key($solution);
    $passed = &frcaptcha_login_solutions_passed_in_request();

    if (!isset($passed[$key])) {
        $userId = get_transient($key);
        if ($userId === false || (int) $userId !== (int) $user->ID) {
            return false;
        }

        delete_transient($key);
        $passed[$key] = array('user_id' => (int) $user->ID, 'verified' => false);
    }

    return $passed[$key]['user_id'] === (int) $user->ID;
}

function frcaptcha_wp_login_remember_solution($user)
{
    if (!($user instanceof WP_User)) {
        return $user;
    }

    $key = frcaptcha_login_solution_key(frcaptcha_get_sanitized_frcaptcha_solution_from_post());
    $passed = frcaptcha_login_solutions_passed_in_request();
    if (isset($passed[$key]) && $passed[$key]['verified'] && $passed[$key]['user_id'] === (int) $user->ID) {
        set_transient($key, (int) $user->ID, FRCAPTCHA_LOGIN_REUSE_TTL);
    }

    return $user;
}

function frcaptcha_login_solution_key($solution)
{
    return 'frcaptcha_login_' . hash('sha256', $solution);
}

function &frcaptcha_login_solutions_passed_in_request()
{
    static $passed = array();
    return $passed;
}


/* Remove the captcha hook, when Ultimate Member is used, so it does not get called twice */
add_filter('um_submit_form_errors_hook_login', 'remove_filter_authenticate');

function remove_filter_authenticate($credentials)
{
    remove_filter('wp_authenticate_user', 'frcaptcha_wp_login_validate', 20);

    return $credentials;
}
