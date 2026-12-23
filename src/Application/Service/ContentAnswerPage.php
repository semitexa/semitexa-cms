<?php

declare(strict_types=1);

namespace Semitexa\Cms\Application\Service;

use Semitexa\Cms\Domain\Model\ContentRows;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Os\Application\Service\OsAppHead;

/**
 * What the console renders when it is not editing one record.
 *
 * A list of what is here; a choice between several places that could have been
 * meant; and the short answers — nothing was asked for, a name matched nothing,
 * a ref names nothing, the module does not author here or refused, a record is
 * about to be taken off the site.
 *
 * They left {@see ContentEditorPage} because they are not the editor, and the
 * structural budget is what said so out loud: six of them arrived in one day as
 * the CMS learned to list, create and remove, and the class crossed the outlier
 * threshold on methods that render a sentence and a link.
 *
 * The boundary is not size. Everything here answers a question about the site;
 * the editor renders ONE record with fields, a draft and a save. A grid that
 * grew a "new item" button belongs on this side of that line, not the other.
 */
#[AsService]
final class ContentAnswerPage
{
    /**
     * A ref that names nothing.
     *
     * The deletion hint belongs HERE and only here: something was asked for by
     * name or by ref and could not be found, which really is what a removed
     * record looks like. It used to be shown when nothing had been asked for at
     * all, so opening the editor with no ref told the author a record they never
     * named might have been deleted — an accusation out of thin air.
     */
    public function renderMissing(string $ref): string
    {
        return $this->emptyState(
            CmsText::html('answer.missing.headline', ['ref' => $ref], 'Nothing to open for “{{ref}}”.'),
            CmsText::html('answer.missing.hint', [], 'The record may have been deleted — refresh the map.'),
        );
    }

    /**
     * Nothing was asked for.
     *
     * Not an error and not a deletion: the editor was opened without a place,
     * which is what happens when a dialog is raised before anything is chosen.
     * The map is the action — {@see ContentEditorHandler} renders it as a
     * chooser when it has one, and this is the fallback for a site that has
     * none yet.
     */
    public function renderNothingChosen(): string
    {
        return $this->emptyState(
            CmsText::html('answer.nothing_chosen.headline', [], 'Choose what to open.'),
            CmsText::html(
                'answer.nothing_chosen.hint',
                [],
                'This console shows the pages and lists of the site map. The map has not been built yet — {{command}}.',
                ['command' => '<code>cms:map:build</code>'],
            ),
        );
    }

    /**
     * A name nobody on the map is called.
     *
     * Distinct from {@see renderMissing()} on purpose. A ref that resolves to
     * nothing may well be a deleted record; a NAME that matches nothing is
     * usually just a name this site never used, and telling the author their
     * work may have been deleted because they said "Contacts" instead of
     * "Kontakty" is the same accusation in a different place.
     */
    public function renderNameNotFound(string $name): string
    {
        return $this->emptyState(
            CmsText::html('answer.name_not_found.headline', ['name' => $name], 'Found nothing called “{{name}}”.'),
            CmsText::html('answer.name_not_found.hint', [], 'Ask for a list of the content to see what is here.'),
        );
    }

    /** The module lists these records and does not author them. */
    public function renderCannotCreate(string $ref): string
    {
        return $this->emptyState(
            CmsText::html('answer.cannot_create.headline', [], 'A record cannot be created here.'),
            CmsText::html(
                'answer.cannot_create.hint',
                ['ref' => $ref],
                'The list “{{ref}}” shows records that another module maintains.',
            ),
        );
    }

    /**
     * The module refused, or created something nothing can open.
     *
     * The module's own message is shown rather than swallowed: it is the only
     * party that knows why, and an author told "it failed" learns nothing.
     */
    public function renderCreateFailed(string $ref, string $why): string
    {
        return $this->emptyState(
            CmsText::html('answer.create_failed.headline', ['ref' => $ref], 'Could not create a record in “{{ref}}”.'),
            $this->escape($why),
        );
    }

    /** Why this record cannot be taken off the site. */
    public function renderCannotRemove(string $ref, string $why): string
    {
        return $this->emptyState(
            CmsText::html('answer.cannot_remove.headline', ['ref' => $ref], 'Cannot remove “{{ref}}”.'),
            $this->escape($why),
        );
    }

    /**
     * Name the thing before removing it.
     *
     * A row's delete control sits next to its title in a list, which is exactly
     * where a misclick lives, so the first post never removes — it asks, and it
     * says what will go by NAME rather than by ref. The wording promises only
     * what the CMS can deliver: the item stops being on the site. Whether the
     * module keeps a copy is the module's business, and claiming otherwise here
     * would be a promise this package cannot keep.
     */
    public function renderConfirmRemoval(string $ref, string $title, string $collectionRef, string $csrfToken): string
    {
        $question = CmsText::html('remove.confirm.title', ['title' => $title], 'Remove “{{title}}”?');
        $explain = CmsText::html(
            'remove.confirm.body',
            [],
            'The record will disappear from the site. What happens to it is up to the module that maintains it — it may keep its own copy.',
        );
        $cancel = CmsText::html('remove.cancel', [], 'Cancel');
        $confirm = CmsText::html('remove.submit', [], 'Remove');
        $lang = CmsText::language();
        $title = $this->escape($title);
        $ref = $this->escape($ref);
        $collectionRef = $this->escape($collectionRef);
        $csrfToken = $this->escape($csrfToken);
        $back = '/os/app/cms?ref=' . rawurlencode($collectionRef);
        $head = OsAppHead::html();

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
{$head}
<style>
  body.os-app{display:grid;place-items:center;min-height:100vh;text-align:center}
  .ask{max-width:460px}
  .ask p{margin:8px 0 24px}
  .row{display:flex;gap:12px;justify-content:center}
  a.btn{display:inline-flex;align-items:center;min-height:40px;padding:0 18px;border:1px solid rgba(var(--os-line-rgb),.4);border-radius:10px;color:var(--os-text-2);font-weight:600;font-size:14px;text-decoration:none}
  body.os-app button{background:var(--os-danger);color:var(--os-win-body)}
</style></head>
<body class="os-app"><div class="ask">
<h1>{$question}</h1>
<p>{$explain}</p>
<div class="row">
<a class="btn" href="{$back}">{$cancel}</a>
<form method="post" action="/os/app/cms/delete">
<input type="hidden" name="ref" value="{$ref}">
<input type="hidden" name="collection" value="{$collectionRef}">
<input type="hidden" name="confirm" value="1">
<input type="hidden" name="_csrf" value="{$csrfToken}">
<button type="submit">{$confirm}</button>
</form>
</div></div></body></html>
HTML;
    }

    /**
     * @param string $csrfToken needed by either control; both post, because a
     *        GET that writes can be followed by a crawler or a prefetch.
     * @param bool $canCreate whether the module authors into this collection
     * @param bool $canRemove whether it also lets items be taken off the site
     *
     * Creating and removing are asked for separately because they are separate
     * rights: a module may offer either, both or neither, and a control that
     * answers with a refusal teaches an author the console is unreliable.
     */
    public function renderRows(
        ContentRows $rows,
        string $ref,
        string $csrfToken = '',
        bool $canCreate = false,
        bool $canRemove = false,
    ): string
    {
        $title = $this->escape($rows->title);
        $count = $rows->total;

        $create = '';
        if ($canCreate && $csrfToken !== '' && $ref !== '') {
            $create = '<form class="new" method="post" action="/os/app/cms/create">'
                . '<input type="hidden" name="ref" value="' . $this->escape($ref) . '">'
                . '<input type="hidden" name="_csrf" value="' . $this->escape($csrfToken) . '">'
                . '<button type="submit">' . CmsText::html('rows.new', [], '+ New record') . '</button></form>';
        }

        $removeTitle = CmsText::html('rows.remove_title', [], 'Remove from the site');
        $untitled = CmsText::t('rows.untitled', [], 'Untitled');
        $items = '';
        foreach ($rows->rows as $row) {
            $meta = $row->meta === [] ? '' : '<span class="meta">' . $this->escape(implode(' · ', $row->meta)) . '</span>';
            $remove = '';
            if ($canRemove && $csrfToken !== '' && $ref !== '') {
                // A GET link would let a crawler or a prefetch remove content,
                // so it posts — and the post it makes only ASKS.
                $remove = '<form class="rm" method="post" action="/os/app/cms/delete">'
                    . '<input type="hidden" name="ref" value="' . $this->escape($row->ref) . '">'
                    . '<input type="hidden" name="collection" value="' . $this->escape($ref) . '">'
                    . '<input type="hidden" name="_csrf" value="' . $this->escape($csrfToken) . '">'
                    . '<button type="submit" title="' . $removeTitle . '">×</button></form>';
            }

            $items .= '<div class="row-wrap">'
                . '<a class="row" href="/os/app/cms?ref=' . rawurlencode($row->ref) . '">'
                . '<span class="row__title">' . $this->escape($row->title !== '' ? $row->title : $untitled) . '</span>'
                . $meta . '</a>' . $remove . '</div>';
        }

        if ($items === '') {
            // Empty and past-the-end are different facts. Saying "empty"
            // about a collection that holds forty records is the console
            // stating something false about the site — the same conflation
            // fixed in the chat listing, still standing here.
            $items = $rows->total > 0
                ? '<p class="empty">' . CmsText::html('rows.page_empty', [], 'Nothing on this page.') . ' '
                    . '<a href="/os/app/cms?ref=' . rawurlencode($ref) . '&page=1">'
                    . CmsText::html('rows.first_page', [], 'Go to the first page') . '</a></p>'
                : '<p class="empty">' . CmsText::html('rows.empty', [], 'Nothing here yet.') . '</p>';
        }

        $pager = '';
        if ($rows->pages() > 1) {
            $base = '/os/app/cms?ref=' . rawurlencode($ref) . '&page=';
            $back = CmsText::html('rows.previous', [], '← Previous');
            $forward = CmsText::html('rows.next', [], 'Next →');
            $prev = $rows->hasPrevious()
                ? '<a class="page" href="' . $base . ($rows->page - 1) . '">' . $back . '</a>'
                : '<span class="page page--off">' . $back . '</span>';
            $next = $rows->hasNext()
                ? '<a class="page" href="' . $base . ($rows->page + 1) . '">' . $forward . '</a>'
                : '<span class="page page--off">' . $forward . '</span>';
            $pager = '<div class="pager">' . $prev
                . '<span class="page-of">' . $rows->page . ' / ' . $rows->pages() . '</span>' . $next . '</div>';
        }

        $lang = CmsText::language();
        $head = OsAppHead::html();

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
{$head}
<style>
  body.os-app{height:100vh;padding:0;display:flex;flex-direction:column}
  .bar{display:flex;align-items:center;gap:12px;padding:20px 28px;border-bottom:1px solid var(--os-hairline)}
  .bar .count{padding:2px 10px;border-radius:999px;font-size:13px;color:var(--os-text-3);background:rgba(var(--os-line-rgb),.16)}
  .new{margin-left:auto}
  .list{flex:1;overflow:auto;padding:16px 28px}
  .row-wrap{display:flex;align-items:stretch;margin-bottom:8px;background:var(--os-card);border:1px solid var(--os-hairline);border-radius:12px;overflow:hidden}
  .row-wrap:hover{border-color:rgba(var(--accent-rgb),.55)}
  .row{flex:1;min-width:0;display:flex;flex-direction:column;gap:3px;padding:14px 18px;text-decoration:none}
  .row__title{font-weight:500;color:var(--os-text);overflow-wrap:anywhere}
  .meta{font-size:13px;color:var(--os-text-mute)}
  .rm{display:flex}
  body.os-app .rm button{height:100%;padding:0 18px;border-radius:0;background:transparent;color:var(--os-text-mute);font-size:18px;font-weight:400}
  body.os-app .rm button:hover{color:var(--os-danger);background:color-mix(in srgb,var(--os-danger) 12%,transparent);filter:none}
  .list .empty{padding:40px 0;text-align:center}
  .pager{display:flex;align-items:center;gap:16px;padding:14px 28px;border-top:1px solid var(--os-hairline);font-size:14px}
  .page{text-decoration:none}
  .page--off{color:var(--os-text-dim)}
  .page-of{margin-left:auto;color:var(--os-text-mute)}
</style></head>
<body class="os-app">
  <div class="bar"><h1>{$title}</h1><span class="count">{$count}</span>{$create}</div>
  <div class="list">{$items}</div>
  {$pager}
</body></html>
HTML;
    }

    /** Both arguments are HTML already: each caller escapes what it puts in. */
    private function emptyState(string $headline, string $hint): string
    {
        $lang = CmsText::language();
        $head = OsAppHead::html();

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}"><head><meta charset="UTF-8"><title>—</title>
{$head}
<style>
  body.os-app{display:grid;place-items:center;min-height:100vh;text-align:center}
  .say{max-width:560px}
  .say b{display:block;margin-bottom:6px;font-size:18px;font-weight:600;color:var(--os-text)}
  code{padding:2px 8px;border-radius:6px;background:rgba(var(--os-line-rgb),.16);color:var(--os-text)}
</style></head>
<body class="os-app"><div class="say"><b>{$headline}</b>{$hint}</div></body></html>
HTML;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
