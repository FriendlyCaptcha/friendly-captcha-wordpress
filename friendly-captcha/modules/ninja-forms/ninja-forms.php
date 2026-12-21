<?php

add_filter('ninja_forms_display_after_fields', 'frcaptcha_ninja_forms_render', 20, 2);
add_filter('ninja_forms_submit_data', 'frcaptcha_ninja_forms_validate', -100);
add_action('admin_init', 'frcaptcha_ninja_forms_register_settings');

function frcaptcha_ninja_forms_render($html, $form_id)
{
    if (frcaptcha_ninja_forms_is_excluded($form_id)) {
        return $html;
    }

    $plugin = FriendlyCaptcha_Plugin::$instance;
    if (!$plugin->is_configured()) {
        return $html;
    }

    // Ninja Forms inserts the widget through JavaScript.
    frcaptcha_enqueue_widget_scripts(true);
    $widget = frcaptcha_generate_widget_tag_from_plugin($plugin);

    wp_enqueue_script(
        'frcaptcha-ninja-forms',
        plugin_dir_url(__FILE__) . 'script.js',
        array('jquery', 'nf-front-end'),
        FriendlyCaptcha_Plugin::$version,
        true
    );

    return $html . '<div class="frcaptcha-ninja-forms" data-response-field="'
        . esc_attr($plugin->get_solution_field_name()) . '">' . $widget . '</div>';
}

function frcaptcha_ninja_forms_validate($data)
{
    $solution = null;
    // Remove the proof before Ninja Forms processes, saves or mails the submission.
    if (isset($data['extra']) && is_array($data['extra'])) {
        $solution = $data['extra']['frcaptcha_response'] ?? null;
        unset($data['extra']['frcaptcha_response']);
    }

    if (frcaptcha_ninja_forms_is_excluded($data['id'])) {
        return $data;
    }

    $plugin = FriendlyCaptcha_Plugin::$instance;
    if (!$plugin->is_configured()) {
        return $data;
    }

    // Widget states such as ".ERROR" are verified too, so submissions still go through during an outage.
    if (!is_string($solution) || trim($solution) === '') {
        frcaptcha_ninja_forms_reject(
            $data['id'],
            FriendlyCaptcha_Plugin::default_error_user_message() . __(" (captcha missing)", "frcaptcha"),
            'captcha missing'
        );
    }

    $verification = frcaptcha_verify_captcha_solution(
        $solution,
        $plugin->get_sitekey(),
        $plugin->get_api_key(),
        'ninja-forms'
    );
    if (!$verification['success']) {
        frcaptcha_ninja_forms_reject(
            $data['id'],
            FriendlyCaptcha_Plugin::default_error_user_message(),
            reset($verification['error_codes']) ?: 'verification failed'
        );
    }

    return $data;
}

function frcaptcha_ninja_forms_reject($form_id, $message, $reason)
{
    if (WP_DEBUG) {
        // Ninja Forms keeps its own log entries in the database without showing them, so use the PHP log
        // like the rest of the plugin. The form ID comes from the request, so keep only its expected characters.
        trigger_error(sprintf(
            /* translators: 1: Ninja Forms form ID, 2: reason, such as an error code */
            __('Friendly Captcha rejected a Ninja Forms submission to form %1$s: %2$s', 'frcaptcha'),
            is_scalar($form_id) ? preg_replace('/[^0-9_]/', '', (string) $form_id) : '',
            $reason
        ));
    }

    // Reply in Ninja Forms' AJAX format before any fields or actions are processed.
    wp_send_json(array(
        'data' => array('form_id' => $form_id),
        'errors' => array('form' => array('frcaptcha_verification' => esc_html($message))),
        'debug' => array(),
    ));
}

function frcaptcha_ninja_forms_is_excluded($form_id)
{
    // Repeated renders get instance IDs such as 3_1. Exclusions use the saved base ID.
    if (!(is_int($form_id) || is_string($form_id)) || !preg_match('/^([1-9][0-9]*)(?:_[0-9]+)?$/D', (string) $form_id, $matches)) {
        return false;
    }

    $excluded_ids = preg_split('/[\s,]+/', (string) get_option('frcaptcha_ninja_forms_excluded_forms', ''), -1, PREG_SPLIT_NO_EMPTY);
    return in_array($matches[1], $excluded_ids, true);
}

function frcaptcha_ninja_forms_register_settings()
{
    if (!function_exists('Ninja_Forms')) {
        return;
    }

    register_setting(FriendlyCaptcha_Plugin::$option_group, 'frcaptcha_ninja_forms_excluded_forms', array(
        'sanitize_callback' => 'frcaptcha_ninja_forms_sanitize_exclusions',
    ));
    add_settings_field(
        'frcaptcha_settings_ninja_forms_excluded',
        __('Excluded Ninja Forms', 'frcaptcha'),
        'frcaptcha_settings_field_callback',
        'friendly_captcha_admin',
        'frcaptcha_integrations_settings_section',
        array(
            'option_name' => 'frcaptcha_ninja_forms_excluded_forms',
            'description' => esc_html__('Optional. Enter comma-separated form IDs. Leave empty to protect all Ninja Forms.', 'frcaptcha'),
            'type' => 'text',
        )
    );
}

function frcaptcha_ninja_forms_sanitize_exclusions($value)
{
    if (is_string($value) && !preg_match('/[^0-9,\s]/', $value)) {
        $ids = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        if (!preg_grep('/^[1-9][0-9]*$/D', $ids, PREG_GREP_INVERT)) {
            return implode(', ', array_unique($ids));
        }
    }

    add_settings_error('frcaptcha_ninja_forms_excluded_forms', 'invalid_form_ids', __('Enter a comma-separated list of positive numeric form IDs.', 'frcaptcha'));
    return get_option('frcaptcha_ninja_forms_excluded_forms', '');
}
