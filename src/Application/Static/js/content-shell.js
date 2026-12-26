// The editor shell: knowing whether your work is safe, and reaching the
// settings without losing sight of the text.
//
// Everything here is an enhancement over a form that already works. With this
// file blocked the page is still a title, a body and a Save button — which
// is why nothing below is required for a save to happen.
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

  var form = document.querySelector('form[data-editor]');
  if (!form) { return; }

  var state = document.getElementById('state');
  var dirty = false;
  var sent = false;

  // --- is my work safe? ---------------------------------------------------
  //
  // An author who cannot tell saved from unsaved saves constantly, or not at
  // all. Three words in the bar remove the question.

  function setState(next) {
    if (!state) { return; }
    state.dataset.state = next;
    state.textContent = next === 'dirty' ? t('state.dirty', 'Unsaved changes')
      : next === 'saving' ? t('state.saving', 'Saving…')
      : t('state.saved', 'Saved');
  }

  // What there is to lose: a change, a picture on its way, and a text that was
  // sent, until the answer is here. The OS reads it before it closes a window:
  // the frame is taken off the page, and the browser asks nothing about that.
  function tell() {
    document.documentElement.toggleAttribute('data-unsaved', dirty || sent || pending > 0);
  }

  function markDirty() {
    if (dirty) { return; }
    dirty = true;
    tell();
    setState('dirty');
  }

  // A file that was picked is no change yet: it is one when it has arrived.
  function wrote(event) { if (event.target.type !== 'file') { markDirty(); } }

  form.addEventListener('input', wrote);
  form.addEventListener('change', wrote);
  // Trix writes through a hidden input, whose programmatic updates raise no
  // input event — so the editor's own change event is the only signal here.
  document.addEventListener('trix-change', markDirty);

  form.addEventListener('submit', function (event) {
    // Saving mid-upload would post the PREVIOUS id — the author would watch the
    // picture they chose not arrive, with nothing to explain it. Nothing is
    // sent, so the page stays as unsaved as it was.
    if (pending > 0) { event.preventDefault(); return; }
    setState('saving');
    // The browser is not to ask about the save itself. Where nothing was
    // changed since the answer before, what is sent is what is stored.
    sent = sent || dirty;
    dirty = false;
  });

  // The browser only honours this when the author has interacted with the
  // page, which is exactly when there is something to lose.
  window.addEventListener('beforeunload', function (event) {
    if (!dirty && pending === 0) { return; }
    event.preventDefault();
    event.returnValue = '';
  });

  // Ctrl+S is what a person who writes for a living already presses.
  document.addEventListener('keydown', function (event) {
    if ((event.ctrlKey || event.metaKey) && (event.key === 's' || event.key === 'S')) {
      event.preventDefault();
      if (typeof form.requestSubmit === 'function') { form.requestSubmit(); } else { form.submit(); }
    }
  });

  // --- the properties drawer ----------------------------------------------

  function toggleProps() {
    var open = document.body.classList.toggle('props');
    var buttons = form.querySelectorAll('[data-act="props"][aria-expanded]');
    for (var i = 0; i < buttons.length; i++) {
      buttons[i].setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    if (open) {
      var first = document.querySelector('.panel__body input, .panel__body textarea');
      if (first) { first.focus(); }
    }
  }

  form.addEventListener('click', function (event) {
    var act = event.target.closest ? event.target.closest('[data-act]') : null;
    if (!act) { return; }
    if (act.dataset.act === 'props') { event.preventDefault(); toggleProps(); }
  });

  // --- the cover image ----------------------------------------------------
  //
  // An enhancement over a control that already posts: the hidden input carries
  // the asset id, so with this file blocked the field still submits whatever it
  // was loaded with. What is added is choosing a new one and taking one off.
  //
  // Clearing writes an EMPTY STRING rather than removing the input. A field
  // that vanishes from the post is a field the module cannot tell apart from
  // one nobody touched — which is the difference between "leave the picture"
  // and "take the picture off".

  var UPLOAD_URL = '/os/app/cms/media';
  var ACCEPTED = ['image/jpeg', 'image/png', 'image/webp'];
  // As long as content-editor.js gives one: Save waits for it, and must not wait for ever.
  var UPLOAD_TIMEOUT_MS = 120000;

  // Each selection starts its own request, and they do not finish in order.
  // Without a generation the second choice can be overwritten by the first
  // arriving late — and a clear can be undone by a response for the image the
  // author just removed. A response whose generation is no longer current is
  // dropped.
  //
  // The counter lives ON THE COVER, and that is not tidiness. It used to be one
  // number for the page, which was right while a page had one cover; a page of
  // blocks has a picker per image block, so starting an upload in the second
  // block bumped the shared number and threw away the first block's successful
  // response. That block then just stayed empty, with no error and no clue.
  //
  // `pending` stays shared on purpose: it guards the SUBMIT, and the question
  // there is whether ANY upload is still in flight, one into the text included
  // (content-editor.js tells of those).
  var pending = 0;

  function uploads(by) {
    pending += by;
    setState(pending > 0 ? 'saving' : dirty ? 'dirty' : sent ? 'saving' : 'clean');
    tell();
  }
  form.addEventListener('cms:upload', function (event) { uploads(event.detail); });

  function bumpGeneration(cover) {
    if (!cover) { return 0; }
    cover.__coverGeneration = (cover.__coverGeneration || 0) + 1;
    return cover.__coverGeneration;
  }

  function csrfToken() {
    var input = form.querySelector('input[name="_csrf"]');
    return input ? input.value : '';
  }

  function coverShow(cover, assetId, url) {
    var hidden = cover.querySelector('input[type="hidden"]');
    var img = cover.querySelector('.cover__img');
    var empty = cover.querySelector('.cover__empty');
    var clear = cover.querySelector('.cover__clear');
    var pick = cover.querySelector('.cover__pick');
    var has = !!assetId;

    if (hidden) { hidden.value = assetId; }
    if (img) { img.hidden = !has; if (has && url) { img.src = url; } }
    if (empty) { empty.hidden = has; }
    if (clear) { clear.hidden = !has; }
    // The label is the only affordance when there is nothing yet, so it has to
    // say which of the two things it does.
    var pickText = pick ? pick.querySelector('span') : null;
    if (pickText) { pickText.textContent = has ? t('image.replace', 'Replace') : t('image.choose', 'Choose image'); }
    markDirty();
  }

  function coverFail(cover, message) {
    var err = cover.querySelector('.cover__err');
    if (!err) { return; }
    err.textContent = message;
    err.hidden = false;
  }

  form.addEventListener('change', function (event) {
    var input = event.target;
    if (!input.matches || !input.matches('.cover__file')) { return; }

    var cover = input.closest('.cover');
    var file = input.files && input.files[0];
    input.value = '';
    if (!cover || !file) { return; }

    var err = cover.querySelector('.cover__err');
    if (err) { err.hidden = true; }

    // Checked here so an obvious mistake costs nothing; the ingest checks the
    // BYTES, which is the check that decides.
    if (ACCEPTED.indexOf(file.type) === -1) {
      coverFail(cover, t('image.only_images', 'Only images can be added: JPEG, PNG or WebP.'));
      return;
    }

    var data = new FormData();
    data.append('file', file);
    data.append('_csrf', csrfToken());

    var generation = bumpGeneration(cover);
    var limit = new AbortController();
    var timer = setTimeout(function () { limit.abort(); }, UPLOAD_TIMEOUT_MS);
    uploads(1);

    fetch(UPLOAD_URL, { method: 'POST', body: data, headers: { 'Accept': 'application/json' }, signal: limit.signal })
      .then(function (response) { return response.json().then(function (body) { return { ok: response.ok, body: body }; }); })
      .then(function (result) {
        // Superseded by a later choice, or by the author clearing the field.
        if (generation !== cover.__coverGeneration) { return; }
        if (!result.ok || !result.body || !result.body.assetId) {
          // The server says which collection refused it and why — wrong format,
          // too large, over quota — and the author is standing there waiting.
          coverFail(cover, (result.body && result.body.error) || t('image.save_failed', 'Could not save the image.'));
          return;
        }
        coverShow(cover, result.body.assetId, result.body.url);
      })
      .catch(function () {
        if (generation !== cover.__coverGeneration) { return; }
        coverFail(cover, limit.signal.aborted
          ? t('upload.too_slow', 'The upload is taking too long. Try again.')
          : t('image.save_failed', 'Could not save the image.'));
      })
      .then(function () { clearTimeout(timer); uploads(-1); });
  });

  form.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('.cover__clear') : null;
    if (!button) { return; }
    event.preventDefault();
    // Supersedes anything in flight FOR THIS COVER, so a late response cannot
    // put back the image the author just removed — and cannot cancel an upload
    // running in a different block either.
    var cover = button.closest('.cover');
    bumpGeneration(cover);
    coverShow(cover, '', '');
  });

  // A save the server refused comes back with what was typed, and that is
  // stored nowhere yet.
  if (form.hasAttribute('data-unsaved')) { markDirty(); } else { setState('clean'); }
})();
