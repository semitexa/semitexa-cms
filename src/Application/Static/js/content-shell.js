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
  var dirty = false;  // changed since it was sent last
  var going = false;  // a save is on its way
  var sent = false;   // and what it took along is stored nowhere yet
  var wanted = null;  // the button that was pressed for a save while it had to wait, or true: an older browser does not say which
  var picking = false; // a file is being chosen, for a field that is on the page now

  // --- is my work safe? ---------------------------------------------------
  //
  // An author who cannot tell saved from unsaved saves constantly, or not at
  // all. Three words in the bar remove the question.

  function show() {
    // The OS reads it before it closes a window: the frame is taken off the
    // page, and the browser asks nothing about that.
    document.documentElement.toggleAttribute('data-unsaved', atRisk());
    var next = dirty && !wanted ? 'dirty' : busy() ? 'saving' : 'clean';
    if (!state || state.dataset.state === next) { return; }
    state.dataset.state = next;
    state.textContent = next === 'dirty' ? t('state.dirty', 'Unsaved changes')
      : next === 'saving' ? t('state.saving', 'Saving…')
      : t('state.saved', 'Saved');
  }

  // What there is to lose: a change, a picture on its way, and a text that was
  // sent, until the answer is here.
  function atRisk() { return dirty || sent || pending > 0; }

  // One save at a time. And one over an upload would post the PREVIOUS id: the
  // author would watch the picture they chose not arrive, with nothing to explain it.
  function busy() { return going || pending > 0; }

  function markDirty() {
    dirty = true;
    show();
  }

  // A file that was picked is no change yet: it is one when it has arrived.
  form.addEventListener('input', function (event) { if (event.target.type !== 'file') { markDirty(); } });
  // A field says `change` when it is left, and it may have been saved by then. Of a block that was added,
  // moved or taken away nothing else is said (content-blocks.js).
  form.addEventListener('change', function (event) { if (event.target.matches('[data-blocks]')) { markDirty(); } });
  // Trix writes through a hidden input, whose programmatic updates raise no
  // input event — so the editor's own change event is the only signal here.
  document.addEventListener('trix-change', markDirty);

  // The browser only honours this when the author has interacted with the
  // page, which is exactly when there is something to lose.
  window.addEventListener('beforeunload', function (event) {
    if (!atRisk()) { return; }
    event.preventDefault();
    event.returnValue = '';
  });

  // Ctrl+S is what a person who writes for a living already presses.
  document.addEventListener('keydown', function (event) {
    if ((event.ctrlKey || event.metaKey) && (event.key === 's' || event.key === 'S')) {
      event.preventDefault();
      var before = failures;
      told(function () { if (failures === before) { pressSave(); } });
    }
  });

  /**
   * After the text has told of the last key: Trix writes its field on the next frame, and Ctrl+S comes sooner than that.
   * A tab that was left meanwhile draws no frames.
   */
  function told(then) {
    var once = function () { cancelAnimationFrame(frame); clearTimeout(timer); then(); };
    var frame = requestAnimationFrame(once);
    var timer = setTimeout(once, 100);
  }

  function pressSave() { form.querySelector('.top__acts [type="submit"]').click(); }

  // The input for a picture into the text is no part of the form: the editor puts it at the end of the page.
  ['click', 'change', 'cancel'].forEach(function (type) {
    document.addEventListener(type, function (event) { if (event.target.type === 'file') { picking = type === 'click'; } });
  });

  // --- saving -------------------------------------------------------------
  //
  // The page stays, and the answer is put into it. A form that is posted goes
  // to whatever answers: the page of a gateway in trouble, the browser's own
  // for a line that is down, one that says sign in. The text goes with the page
  // it was on, and nobody else has it.

  // Long for a slow line, and nobody waits for ever for a dead one.
  var SAVE_TIMEOUT_MS = 60000;

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    if (busy()) { wanted = event.submitter || true; show(); return; }
    save(event.submitter);
  });

  /** Something that Save had to wait for has come. Pressed again, it waits for the rest. */
  function goOn() {
    var goes = dirty && wanted;
    wanted = busy() ? wanted : null;
    show();
    // What a notice offered went with it, when an answer has come since.
    if (goes && goes.isConnected) { goes.click(); } else if (goes) { pressSave(); }
  }

  /** `by` is Save, or the button of a notice: that one is for this save alone, and has the last word as in a posted form. */
  function save(by) {
    form.dispatchEvent(new Event('cms:save', { bubbles: true }));
    var fields = new URLSearchParams();
    // The lines end as a posted form ends them.
    new FormData(form).forEach(function (value, name) { fields.append(name, value.replace(/\r\n|\r|\n/g, '\r\n')); });
    fields.set('_csrf', csrfToken());
    if (by && by.name) { fields.set(by.name, by.value); }
    var mine = values(form.querySelector('.body'));
    var limit = new AbortController();
    setTimeout(function () { limit.abort(); }, SAVE_TIMEOUT_MS);
    going = true;
    sent = dirty;
    dirty = false;
    show();

    fetch(form.getAttribute('action'), {
      method: 'POST',
      body: fields,
      headers: { 'Accept': 'text/html' },
      signal: limit.signal,
    })
      .then(function (response) { return response.text().then(function (html) { return { status: response.status, html: html }; }); })
      .catch(function () { return { status: 0, html: '' }; })
      .then(function (answer) {
        var page = new DOMParser().parseFromString(answer.html, 'text/html');
        var theirs = page.querySelector('form[data-editor]');
        // Only the editor's whole page with a word about the save is an answer to it.
        if (theirs && !(theirs.querySelector('.notice') && theirs.querySelector('.body'))) { theirs = null; }
        var there = theirs && values(theirs.querySelector('.body'));
        going = false;
        say(theirs ? theirs.querySelector('.notice') : notice(whyNot(answer.status)));
        if (theirs && !theirs.hasAttribute('data-unsaved')) {
          sent = false;
          // A block that could not be sent is on this page alone, and says why (content-blocks.js).
          if (form.querySelector('[data-block-why][data-true]')) {
            dirty = true;
            form.querySelector('.notice').className = 'notice notice--warn';
            form.querySelector('.notice').append(' ' + t('save.but_image', 'An image block that has no image was not saved: choose one for it, or remove the block.'));
          }
          stored(theirs, page.title);
        } else {
          // Refused, or as unsaved as it was. And the author reads why before it goes again.
          dirty = dirty || sent || theirs !== null;
          wanted = null;
        }
        if (theirs) { basedOn(theirs.querySelector('input[name="_shown"]'), there, mine); }
        goOn();
      });
  }

  /**
   * What the record held when the text here was made of it: the server puts this text over nothing newer. An answer
   * that does not say is of a server that does not ask.
   *
   * A save from another page may have come between this one and the look at the record that the answer shows (`there`).
   * Where this page keeps its own text, that is made of what was stored from here (`data-own`), and not of theirs.
   */
  function basedOn(says, there, mine) {
    var shown = form.querySelector('input[name="_shown"]');
    if (!shown) { return; }
    shown.value = says ? says.value : '';
    if (!says || !says.dataset.own) { return; }
    var body = form.querySelector('.body');
    // A plain field that was left alone since takes what is there, as the whole page does when all were.
    body.querySelectorAll(NAMED + ':not([type="hidden"])').forEach(function (field) {
      if (field.value === mine[field.name] && field.name in there) { field.value = there[field.name]; }
    });
    var here = values(body), own = JSON.parse(says.dataset.own), marks = JSON.parse(shown.value);
    Object.keys(own).forEach(function (name) { if (here[name] !== there[name]) { marks[name] = own[name]; } });
    shown.value = JSON.stringify(marks);
  }

  function whyNot(status) {
    if (status === 401) {
      return t('save.signed_out', 'Not saved: you are signed out. Sign in again in another tab, then press Save here: the text is still on this page.');
    }
    if (status === 404) {
      return t('save.gone', 'Not saved: there is no such record any more. The text is still on this page: copy it.');
    }
    if (status >= 400 && status < 500) {
      return t('save.refused', 'Not saved ({{status}}). The text is still on this page: try again, or copy it.').replace('{{status}}', status);
    }

    return t('save.no_answer', 'The site gave no proper answer, so this text may not be saved. It is still on this page: check your connection and press Save again.');
  }

  function notice(text) {
    var made = document.createElement('p');
    made.className = 'notice notice--bad';
    made.setAttribute('role', 'alert');
    made.textContent = text;
    return made;
  }

  /** Under the bar, in the place of what was said there before. */
  function say(what) {
    var before = form.querySelector('.notice');
    if (before) { before.remove(); }
    form.querySelector('.top').after(what);
  }

  /** It is stored, and the page that came back shows the record as it is now. */
  function stored(theirs, title) {
    var link = form.querySelector('.top__acts a');
    var now = theirs.querySelector('.top__acts a');
    document.title = title;
    if (link) { link.remove(); }
    if (now) { form.querySelector('.top__acts').prepend(now); }
    // Whose the metadata is said to be: nobody types there.
    var whose = form.querySelectorAll('.seo .tag');
    theirs.querySelectorAll('.seo .tag').forEach(function (tag, i) { if (whose[i]) { whose[i].replaceWith(tag.cloneNode(true)); } });
    // Which may be other than what was typed: a title that was trimmed, markup that is not let in. It does not go over
    // what was typed since, nor take the place away from under a picture that is still coming, or being chosen.
    var old = form.querySelector('.body');
    var fresh = theirs.querySelector('.body');
    if (!dirty && pending === 0 && !picking && JSON.stringify(values(old)) !== JSON.stringify(values(fresh))) { renew(old, fresh); }
  }

  // The editor's toolbar has a field of its own, for the address of a link.
  var NAMED = '[name]:not([data-trix-input])';

  /**
   * What the fields hold, by name, however the markup in one is written: the server says `<br />` where the editor
   * says `<br>`. What is typed as it is, is compared as it is.
   */
  function values(body) {
    var box = document.implementation.createHTMLDocument('').createElement('div');
    var held = {};
    body.querySelectorAll(NAMED).forEach(function (field) {
      box.innerHTML = field.type === 'hidden' ? field.value : '';
      held[field.name] = field.type === 'hidden' ? box.innerHTML : field.value;
    });
    return held;
  }

  /** The fresh fields in the place of the old ones, as far down and with the caret where it was. */
  function renew(old, fresh) {
    var at = controls(old).indexOf(document.activeElement);
    var count = controls(old).length;
    var caret = at === -1 ? null : caretOf(document.activeElement);
    var down = scrolled(old).map(function (part) { return part.scrollTop; });
    old.replaceWith(fresh);
    if (at !== -1 && controls(fresh).length === count) { putCaret(controls(fresh)[at], caret); }
    scrolled(fresh).forEach(function (part, i) { part.scrollTop = down[i] || 0; });
  }

  function controls(body) {
    return Array.prototype.slice.call(body.querySelectorAll('input:not([type="hidden"]), textarea, select, button, trix-editor'));
  }

  function scrolled(body) { return Array.prototype.slice.call(body.querySelectorAll('.canvas, .panel__body')); }

  function caretOf(control) {
    return control.editor ? control.editor.getSelectedRange() : [control.selectionStart, control.selectionEnd, control.selectionDirection];
  }

  function putCaret(control, caret) {
    control.focus();
    if (control.editor) { control.editor.setSelectedRange(caret); } else if (typeof caret[0] === 'number') { control.setSelectionRange(caret[0], caret[1], caret[2]); }
  }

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

  // One that failed takes the picture out of what Save was pressed for: the
  // author is told, and decides. Of what Ctrl+S was pressed for too, though it
  // has not come to the button yet.
  var failures = 0;
  function uploads(by, failed) {
    pending += by;
    if (failed) { failures++; wanted = null; }
    goOn();
  }
  // A block that waits for its image is not short of one (content-blocks.js).
  function uploading(cover, by) {
    cover.__uploads = (cover.__uploads || 0) + by;
    cover.toggleAttribute('data-uploading', cover.__uploads > 0);
    cover.dispatchEvent(new Event('cms:uploading', { bubbles: true }));
  }
  form.addEventListener('cms:upload', function (event) { uploads(event.detail.by, event.detail.failed); });

  function bumpGeneration(cover) {
    if (!cover) { return 0; }
    cover.__coverGeneration = (cover.__coverGeneration || 0) + 1;
    return cover.__coverGeneration;
  }

  // Not the one this page was made with: somebody whose session ended here may
  // have signed in again in another tab, and the cookie has the token of that one.
  function csrfToken() {
    var cookie = /(?:^|;\s*)XSRF-TOKEN=([^;]*)/.exec(document.cookie);
    return cookie ? decodeURIComponent(cookie[1]) : '';
  }

  function coverShow(cover, assetId, url) {
    var hidden = cover.querySelector('input[type="hidden"]');
    var img = cover.querySelector('.cover__img');
    var empty = cover.querySelector('.cover__empty');
    var clear = cover.querySelector('.cover__clear');
    var pick = cover.querySelector('.cover__pick');
    var has = !!assetId;

    // Said as a change: a block writes the page of it, and stops asking for an image (content-blocks.js).
    if (hidden) { hidden.value = assetId; hidden.dispatchEvent(new Event('change', { bubbles: true })); }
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
    uploading(cover, 1);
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
          return true;
        }
        coverShow(cover, result.body.assetId, result.body.url);
      })
      .catch(function () {
        if (generation !== cover.__coverGeneration) { return; }
        coverFail(cover, limit.signal.aborted
          ? t('upload.too_slow', 'The upload is taking too long. Try again.')
          : t('image.save_failed', 'Could not save the image.'));
        return true;
      })
      .then(function (failed) { clearTimeout(timer); uploading(cover, -1); uploads(-1, failed); });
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
  if (form.hasAttribute('data-unsaved')) { markDirty(); }
})();
