// Uploads for images dropped into an article body.
//
// Trix hands us an attachment and then waits: until setAttributes() gives it a
// url the figure stays in "pending" state, and until setUploadProgress()
// reaches 100 the author sees a progress bar. Doing nothing at all is what
// leaves a picture stuck half-transparent forever, which is why the failure
// paths below always end by removing the attachment rather than returning
// quietly.
//
// Our own file, not a patch to the vendored bundle: Trix is kept exactly as
// its author ships it, and everything we need is reachable from its events.
(function () {
  'use strict';

  // The page's own words, resolved by the server into the inert JSON block
  // CmsText::scriptStrings() writes. Every call keeps its English: a page
  // rendered without the block still says something a person can read.
  var STR = (function () {
    var node = document.getElementById('cms-strings');
    if (!node) { return {}; }
    try {
      var parsed = JSON.parse(node.textContent || '{}');
      return (parsed && typeof parsed === 'object') ? parsed : {};
    } catch (e) { return {}; }
  }());
  function t(key, fallback) { return typeof STR[key] === 'string' ? STR[key] : fallback; }

  var UPLOAD_URL = '/os/app/cms/media';
  // Kept in step with ContentImageCollection deliberately. The server decides —
  // this only spares the author a round trip and a wait to be told no.
  var ACCEPTED = ['image/jpeg', 'image/png', 'image/webp'];
  // Long enough for a large photograph over a slow line, short enough that a
  // dead connection does not hold the attachment forever.
  var UPLOAD_TIMEOUT_MS = 120000;

  // The session there is by now has it in the cookie, as in content-shell.js.
  function csrfToken() {
    var cookie = /(?:^|;\s*)XSRF-TOKEN=([^;]*)/.exec(document.cookie);
    return cookie ? decodeURIComponent(cookie[1]) : '';
  }

  function tell(form, by, failed) {
    if (form) { form.dispatchEvent(new CustomEvent('cms:upload', { detail: { by: by, failed: failed } })); }
  }

  function announce(editor, message) {
    // The editor is inside a dialog with no room for a toast, and a silent
    // refusal reads as a broken editor. The browser's own dialog is ugly and
    // unmistakable, which is the right trade for something that only fires
    // when a file was rejected.
    window.alert(message);
    void editor;
  }

  document.addEventListener('trix-file-accept', function (event) {
    var file = event.file;
    if (!file) { return; }

    if (ACCEPTED.indexOf(file.type) === -1) {
      event.preventDefault();
      announce(event.target, t('image.only_images', 'Only images can be added: JPEG, PNG or WebP.'));
    }
  });

  document.addEventListener('trix-attachment-add', function (event) {
    var attachment = event.attachment;
    if (!attachment || !attachment.file) { return; }

    var editor = event.target;
    var form = editor.closest('form');

    var data = new FormData();
    data.append('file', attachment.file);
    data.append('_csrf', csrfToken());

    var arrived = false;
    var request = new XMLHttpRequest();
    request.open('POST', UPLOAD_URL, true);
    request.setRequestHeader('Accept', 'application/json');
    // Without this the request has no deadline, and a stalled upload leaves the
    // attachment sitting in the document at whatever progress it reached, with
    // nothing to click and nothing to explain it.
    request.timeout = UPLOAD_TIMEOUT_MS;

    request.upload.addEventListener('progress', function (progress) {
      if (progress.lengthComputable) {
        attachment.setUploadProgress((progress.loaded / progress.total) * 100);
      }
    });

    request.addEventListener('load', function () {
      var body = null;
      try { body = JSON.parse(request.responseText); } catch (e) { body = null; }

      if (request.status >= 200 && request.status < 300 && body && body.url) {
        attachment.setAttributes({ url: body.url, href: body.url });
        arrived = true;
        return;
      }

      attachment.remove();
      announce(editor, (body && body.error) || t('upload.failed', 'Could not upload the image.'));
    });

    request.addEventListener('error', function () {
      attachment.remove();
      announce(editor, t('upload.offline', 'Could not upload the image — check your connection.'));
    });

    request.addEventListener('timeout', function () {
      attachment.remove();
      announce(editor, t('upload.too_slow', 'The upload is taking too long. Try again.'));
    });

    // A navigation or an editor teardown mid-flight ends here; the attachment
    // must go with it rather than stay in the document half-uploaded.
    request.addEventListener('abort', function () {
      attachment.remove();
    });

    // Save waits for it (content-shell.js): the text posted now would hold no picture.
    request.addEventListener('loadend', function () { tell(form, -1, !arrived); });
    tell(form, 1, false);
    request.send(data);
  });
})();
