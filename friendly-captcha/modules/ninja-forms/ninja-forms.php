<?php

add_filter('ninja_forms_display_after_fields', 'frcaptcha_ninja_forms_render');
add_filter('ninja_forms_submit_data', 'frcaptcha_ninja_forms_validate', -100);

function frcaptcha_ninja_forms_render($html)
{
    $plugin = FriendlyCaptcha_Plugin::$instance;
    if (!$plugin->is_configured()) {
        return $html;
    }

    // Ninja Forms inserts the widget through JavaScript and may render without a native form.
    frcaptcha_enqueue_widget_scripts(true);
    $widget = $plugin->get_enable_v2()
        ? frcaptcha_generate_widget_tag_from_plugin($plugin)
        : frcaptcha_v1_generate_widget_tag_from_plugin($plugin, 'auto');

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

    $plugin = FriendlyCaptcha_Plugin::$instance;
    if (!$plugin->is_configured()) {
        return $data;
    }

    $max_length = $plugin->get_enable_v2() ? 16384 : FRCAPTCHA_V1_MAX_SOLUTION_LENGTH;
    if (!is_string($solution) || $solution === '' || strlen($solution) > $max_length
        || $solution[0] === '.' || preg_match('/\s/', $solution)) {
        frcaptcha_ninja_forms_reject($data['id']);
    }

    $verification = frcaptcha_verify_captcha_solution(
        $solution,
        $plugin->get_sitekey(),
        $plugin->get_api_key(),
        'ninja-forms'
    );
    if (!$verification['success']) {
        frcaptcha_ninja_forms_reject($data['id']);
    }

    return $data;
}

function frcaptcha_ninja_forms_reject($form_id)
{
    // Reply in Ninja Forms' AJAX format before any fields or actions are processed.
    wp_send_json(array(
        'data' => array('form_id' => $form_id),
        'errors' => array('form' => array('frcaptcha_verification' => esc_html(FriendlyCaptcha_Plugin::default_error_user_message()))),
        'debug' => array(),
    ));
}
