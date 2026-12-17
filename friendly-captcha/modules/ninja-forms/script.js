/* global jQuery */
(function ($) {
    'use strict';

    var pending = Object.create(null);

    function finish(formId) {
        var attempt = pending[formId];
        if (!attempt) {
            return;
        }

        delete pending[formId];
        var extra = $.extend({}, attempt.model.get('extra'));
        delete extra.frcaptcha_response;
        attempt.model.set('extra', extra);

        // Keep a widget that has yet to finish solving. Renew proofs and expired or errored widgets.
        if (!attempt.response || /^\.(?!EXPIRED|ERROR)/.test(attempt.response) || !attempt.widget.isConnected) {
            return;
        }

        var handle = attempt.widget.frcWidget || attempt.widget.friendlyChallengeWidget;
        if (handle) {
            handle.reset();
        }
    }

    function bind() {
        var forms = window.nfRadio.channel('forms');

        // Ninja Forms serializes its model, so copy the proof into its AJAX data.
        forms.on('after:submitValidation', function (model) {
            var formId = model.get('id');
            var container = document.getElementById('nf-form-' + formId + '-cont');
            var guard = container && container.querySelector('.frcaptcha-ninja-forms');
            if (!guard) {
                return;
            }

            var input = guard.querySelector('input[name="' + guard.dataset.responseField + '"]');
            var response = input ? input.value : '';
            var extra = $.extend({}, model.get('extra'), {frcaptcha_response: response});
            model.set('extra', extra);
            pending[formId] = {model: model, response: response, widget: guard.querySelector('.frc-captcha')};
        });

        forms.on('submit:response', function (response, textStatus, xhr, formId) {
            // Ninja Forms can retry with a refreshed nonce without verifying the proof first.
            if (response && response.errors && response.errors.nonce && response.errors.nonce.new_nonce) {
                return;
            }
            finish(formId);
        });
        forms.on('submit:failed', function (model) {
            finish(model.get('id'));
        });
    }

    // The nf-front-end dependency initializes Radio by the time the document is ready.
    $(bind);
}(jQuery));
