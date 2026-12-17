// Wordfence checks the login over ajax and shows errors without reloading the page, so the form
// would be resubmitted with the solution that was already used.
jQuery(function ($) {
  $(document).ajaxComplete(function (event, xhr, settings) {
    if (typeof settings.data !== "string" || settings.data.indexOf("action=wordfence_ls_authenticate") === -1) {
      return;
    }

    var json = xhr.responseJSON;
    if (!json || !(json.error || json.message)) {
      return;
    }

    if (window.frcaptcha) {
      window.frcaptcha.widgets.forEach(function (w) {
        w.reset();
      });
    } else if (window.friendlyChallenge) {
      window.friendlyChallenge.autoWidget.reset();
    }
  });
});
