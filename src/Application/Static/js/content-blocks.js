// A page of blocks: what the buttons under each passage actually do.
//
// The console owns the page format, so this file owns exactly one job — keep
// the DOM an author edits and the ONE hidden input that submits it in step.
// Everything visible here is nameless markup; the named input is written on
// submit, and on every change, so a save that happens for any other reason
// still carries what the author sees.
//
// Layout never enters the editor's own document. Trix edits the inside of one
// passage and is never handed where that passage sits — measured: Trix 2.1.19
// parses a block attribute value and serialises it away, which is how an
// author loses an alignment they set. Here alignment is a select beside the
// block and a property of the block, so nothing can eat it.
(function () {
  'use strict';

  var FORMAT = 'semitexa.cms.blocks/v1';

  // The list this node belongs to — from INSIDE it, or from anywhere else in
  // the same field. Never from the document: two blocks fields on one page
  // would both answer, and the first one always won.
  function listOf(node) {
    var inside = node.closest('[data-blocks]');
    if (inside) return inside;

    var field = node.closest('.blocks-field');
    return field ? field.querySelector('[data-blocks]') : null;
  }

  function blocksIn(list) {
    return Array.prototype.slice.call(list.querySelectorAll('[data-block]'));
  }

  // What a newer version wrote about a block (ContentBlock::$more) or beside the blocks, and this one does not know.
  function moreOf(node, attribute) {
    try {
      // A number this language would round goes back as it was written, where the browser can say it so.
      return JSON.parse(node.getAttribute(attribute), function (key, value, context) {
        return typeof value === 'number' && context && String(value) !== context.source && JSON.rawJSON
          ? JSON.rawJSON(context.source) : value;
      }) || {};
    } catch (error) {
      return {};
    }
  }

  // With no prototype: `constructor` and `__proto__` are names like any other in a stored block.
  function record(from) {
    return Object.assign(Object.create(null), from);
  }

  // A newer version may keep what is in the block under a name unknown here: with no words or image in it, it is not empty.
  function holdsMore(article) {
    return article.hasAttribute('data-block-more');
  }

  function readBlock(article) {
    var kind = article.getAttribute('data-block-kind') === 'image' ? 'image' : 'text';
    var alignEl = article.querySelector('[data-block-align]');
    var sizeEl = article.querySelector('[data-block-size]');
    var block = record({
      kind: kind,
      payload: '',
      layout: record({
        align: alignEl ? alignEl.value : 'left',
        size: sizeEl ? sizeEl.value : 'full',
      }),
    });

    if (kind === 'text') {
      // Through the input Trix was BOUND to, resolved by its own id: Trix
      // writes the value there, while the editor element's innerHTML carries
      // its cursor targets and block comments. Asking the editor would store
      // the editor's scaffolding as the author's page.
      var editor = article.querySelector('trix-editor');
      var bound = editor ? document.getElementById(editor.getAttribute('input')) : null;
      block.payload = bound ? bound.value : '';
    } else {
      // The picker's own hidden input, found the way content-shell.js finds it.
      var asset = article.querySelector('.cover input[type="hidden"]');
      var alt = article.querySelector('[data-block-alt]');
      block.payload = asset ? asset.value : '';
      if (alt && alt.value !== '') block.alt = alt.value;
    }

    var more = moreOf(article, 'data-block-more');
    Object.keys(more).forEach(function (key) {
      if (key !== 'layout') block[key] = more[key];
    });
    if (more.layout === undefined) return block;

    // An empty choice is the stored one; any other was made here.
    var made = block.layout;
    if (more.layout !== null && Object.getPrototypeOf(more.layout) === Object.prototype) {
      Object.keys(more.layout).forEach(function (key) {
        if (!made[key]) made[key] = more.layout[key];
      });
    } else if (made.align || made.size) {
      block.layout = { align: made.align || 'left', size: made.size || 'full' };
    } else {
      block.layout = more.layout;
    }

    return block;
  }

  /**
   * A description with no image is work of the author's, and there is no figure to store it with: the page is stored
   * without the block. The block says so from the moment the page is sent, not while it is being filled in, and for as
   * long as it is true, but for the time an image is on its way to it. The page holds something unsaved until then
   * (content-shell.js).
   */
  function sayWhatStays(article, block, saving) {
    var why = article.querySelector('[data-block-why]');
    if (!why) return;
    var stays = block.payload === '' && (block.alt || '').trim() !== '' && !holdsMore(article);
    why.toggleAttribute('data-true', stays && (saving || why.hasAttribute('data-true')));
    why.hidden = !why.hasAttribute('data-true') || article.querySelector('[data-uploading]') !== null;
  }

  function collect(list, saving) {
    // Scoped to the owning field, not to the document. Unique ids make a
    // document-wide lookup work today; the rule is that a component reads its
    // own subtree, so that it keeps working when the ids stop being unique.
    var owner = list.closest('.blocks-field');
    var name = list.getAttribute('data-blocks');
    var field = owner ? owner.querySelector('#' + cssEscape(name)) : null;
    if (!field) field = document.getElementById(name);
    if (!field) return;

    var blocks = blocksIn(list).map(function (article) {
      var block = readBlock(article);
      sayWhatStays(article, block, saving === true);
      return { article: article, block: block };
    }).filter(function (read) {
      var block = read.block;
      if (holdsMore(read.article)) return true;
      // An empty passage is a gap nobody meant, and an image block with no
      // picture is a figure with nothing in it. Dropping them on collect keeps
      // the stored page clean without telling the author off mid-edit.
      if (block.kind === 'image') return block.payload !== '';
      // Case-insensitively, for the same reason the PHP side reads it that
      // way: an existing page can hold `<IMG>` until its author touches the
      // editor, and a lowercase-only test dropped that block — picture and
      // all — the first time anything else on the page was saved.
      return block.payload.replace(/<[^>]*>/g, '').trim() !== '' || /<img\b/i.test(block.payload);
    }).map(function (read) { return read.block; });

    // Beside no blocks at all it would be a page that nobody can write on: an empty page is stored as nothing.
    field.value = blocks.length === 0 ? '' : JSON.stringify(Object.assign(
      record({ format: FORMAT, blocks: blocks }), moreOf(list, 'data-blocks-more')));
  }

  /** CSS.escape where the browser has it; the two characters that can break out otherwise. */
  function cssEscape(value) {
    var text = String(value);
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') return CSS.escape(text);
    return text.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
  }

  // From the server-rendered <template> for that kind, NOT from an existing
  // block: cloning a sibling means an empty page can never gain its first
  // block, and a page holding only text can never gain a picture — both
  // buttons just do nothing, which reads as a broken console.
  function newBlock(list, kind) {
    var field = list.closest('.blocks-field');
    var template = field ? field.querySelector('[data-block-template="' + kind + '"]') : null;
    if (!template) return null;

    var copy = template.content.firstElementChild.cloneNode(true);
    bindFreshEditor(copy);

    return copy;
  }

  // A cloned passage needs an id of its own. Trix binds by getElementById, so
  // two passages sharing one would write into a single value and the author
  // would lose a paragraph without a word.
  function bindFreshEditor(article) {
    var old = article.querySelector('trix-editor');
    var input = article.querySelector('input[type="hidden"]');
    if (!old || !input) return;

    var id = 'blk-' + Date.now() + '-' + Math.random().toString(36).slice(2, 8);
    input.id = id;
    input.value = '';

    var editor = document.createElement('trix-editor');
    editor.setAttribute('input', id);
    editor.className = old.className;
    old.parentNode.replaceChild(editor, old);
  }

  document.addEventListener('click', function (event) {
    var target = event.target.closest
      ? event.target.closest('[data-block-move],[data-block-remove],[data-block-add]')
      : null;
    if (!target) return;

    event.preventDefault();

    var list = listOf(target);
    if (!list) return;

    if (target.hasAttribute('data-block-add')) {
      var made = newBlock(list, target.getAttribute('data-block-add'));
      if (made) list.appendChild(made);
      changed(list);
      return;
    }

    var article = target.closest('[data-block]');
    if (!article) return;

    if (target.hasAttribute('data-block-remove')) {
      article.parentNode.removeChild(article);
      changed(list);
      return;
    }

    var up = target.getAttribute('data-block-move') === 'up';
    var sibling = up ? article.previousElementSibling : article.nextElementSibling;
    if (sibling) {
      // insertBefore in both directions: moving down is moving the NEXT one up,
      // which keeps one code path and cannot drift out of step with itself.
      up ? article.parentNode.insertBefore(article, sibling)
         : article.parentNode.insertBefore(sibling, article);
      changed(list);
    }
  });

  // A press of a button is no input to the browser. Said as a change, it is
  // written like one, below, and the page knows it has something unsaved.
  function changed(list) {
    list.dispatchEvent(new Event('change', { bubbles: true }));
  }

  // Layout is chosen with a select, so the page is written the moment it
  // changes: an author who picks «Center» and closes the window should not
  // discover on reopening that only typing was saved.
  document.addEventListener('change', function (event) {
    var list = listOf(event.target);
    if (list) collect(list);
  });

  document.addEventListener('trix-change', function (event) {
    var list = listOf(event.target);
    if (list) collect(list);
  });

  // The save itself, whatever triggered it.
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.querySelectorAll) return;
    form.querySelectorAll('[data-blocks]').forEach(function (list) { collect(list); });
  }, true);

  document.addEventListener('cms:uploading', function (event) {
    var article = event.target.closest('[data-block]');
    if (article) sayWhatStays(article, readBlock(article), false);
  });

  // Sent at last: pressed over an upload, Save waits for the image, and the block is not short of one yet.
  document.addEventListener('cms:save', function (event) {
    event.target.querySelectorAll('[data-blocks]').forEach(function (list) { collect(list, true); });
  });
})();
