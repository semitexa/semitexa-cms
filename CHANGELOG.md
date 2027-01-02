# Changelog

Changes to `semitexa/cms` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2027.01.02.0615 — 2027-01-02

### Changed
- The `content-list` tool is marked as one that changes nothing, so an assistant that asks before changes does not ask before it.

## 2026.12.30.0435 — 2026-12-30

### Changed
- A page text that the editor cannot read, because a newer version wrote it or it is damaged, has no editor over it. The page says so and shows the stored text on request. Before, changes made there were dropped by the save, and the page said "Saved". The title and the other fields are edited and saved as before.
- The title in the page editor looks like a field: it has a frame and shows when the cursor is in it. Tools of the text editor that cannot be used now are pale, not nearly invisible.

### Fixed
- An image block with a description and no image was left out of the saved page, and the page said "Saved". The block now says why it is not saved, and the page stays unsaved until you choose an image or remove the block.
- What a newer version wrote about a page or a block, and this one does not know, stays in the document after a save. It was dropped or replaced by a default without a word. A choice of alignment or size that is not known here is shown as "As it is" until you make another one.
- A stored page with an empty list of blocks opens as an empty page that can be written on. It was taken for one that cannot be read.
- Ctrl+S right after a key saves that key too. The last letter was left out, and it took a second save. If an image is refused at that moment, the save is called off, as with the button.
- An editor, translator, collection or site map of a module gets the services it asks for with `#[InjectAsReadonly]`, also when it is no service itself. Its page failed before. One that cannot be built is left out, and the log names the class and the cause. **Check** the log if an editor or a part of the site map is missing after the update.
