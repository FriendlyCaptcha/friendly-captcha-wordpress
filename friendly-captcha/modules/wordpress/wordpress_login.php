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
}

// How long a verified solution may be replayed by later authentication requests for the same user.
const FRCAPTCHA_LOGIN_REPLAY_TTL = 300;

add_filter('wp_authenticate_user', 'frcaptcha_wp_login_validate', 20, 2);

function frcaptcha_wp_login_validate($user, $password)
{
    if ($user instanceof WP_Error) {
        return $user;
    }

    // When 2FA is configured using Wordfence before 9.0.0, the filter is run twice. We want to skip the second run.
    // Wordfence 9.0.0 dropped this constant without a replacement, see frcaptcha_check_replayed_login_solution.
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

    $replay = frcaptcha_check_replayed_login_solution($solution, $user, $password);
    if ($replay === true) {
        return $user;
    }
    if ($replay === false) {
        // Already verified, so siteverify would reject it as response_duplicate anyway.
        return new WP_Error("frcaptcha-solution-error", $errorPrefix . FriendlyCaptcha_Plugin::default_error_user_message());
    }

    $verification = frcaptcha_verify_captcha_solution($solution, $plugin->get_sitekey(), $plugin->get_api_key());

    if (!$verification["success"]) {
        return new WP_Error("frcaptcha-solution-error", $errorPrefix . FriendlyCaptcha_Plugin::default_error_user_message());
    }

    frcaptcha_remember_login_solution($solution, $user);

    return $user;
}

/**
 * Wordfence 9.0.0 and later authenticate more than once for a single login. There is an admin-ajax
 * preflight (action=wordfence_ls_authenticate) followed by the real wp-login.php POST. When the 2FA
 * code is typed after the password in the password field, each of those also authenticates again
 * with the code split off. A retry after a failed preflight reuses the solution too, because the
 * page is not reloaded. All of these carry the same solution, and the siteverify API rejects every
 * one after the first as response_duplicate.
 *
 * To stay compatible we allow a verified solution to be replayed by the same user within a short
 * window, but only together with the user's correct password. A bot therefore still needs a new
 * solution for every password guess. Only a hash of the solution is stored so that a SQL injection
 * elsewhere on the site cannot yield a replayable solution.
 */
function frcaptcha_login_replay_key($solution)
{
    return 'frcaptcha_login_' . hash('sha256', $solution);
}

function frcaptcha_remember_login_solution($solution, $user)
{
    if (!($user instanceof WP_User)) {
        return;
    }

    set_transient(frcaptcha_login_replay_key($solution), (int) $user->ID, FRCAPTCHA_LOGIN_REPLAY_TTL);
}

/**
 * Returns null if the solution has not been verified before, true if this request may replay it,
 * and false if it was verified before but may not be replayed by this request.
 */
function frcaptcha_check_replayed_login_solution($solution, $user, $password)
{
    $rememberedUserId = get_transient(frcaptcha_login_replay_key($solution));
    if ($rememberedUserId === false) {
        return null;
    }

    if (!($user instanceof WP_User) || (int) $rememberedUserId !== (int) $user->ID) {
        return false;
    }

    return is_string($password) && wp_check_password($password, $user->user_pass, $user->ID);
}


/* Remove the captcha hook, when Ultimate Member is used, so it does not get called twice */
add_filter('um_submit_form_errors_hook_login', 'remove_filter_authenticate');

function remove_filter_authenticate($credentials)
{
    remove_filter('wp_authenticate_user', 'frcaptcha_wp_login_validate', 20);

    return $credentials;
}
