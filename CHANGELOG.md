# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

Based on upstream version 1.0.6.

### Added
- Detect JoomGallery image URLs in article text (`introtext` + `fulltext`): `index.php?option=com_joomgallery&view=image&id=N` in `href`/`src` (also with `&amp;` or double-escaped `&amp;amp;`) and SEF URLs like `/image/N`. Only existing images count; duplicate hits are collapsed.
- Detect `{joomgallery:ID ...}` tags (e.g. `{joomgallery:12 type=image|width=200}`) as image usage, next to `{joomplu:ID}`. A `|` is now accepted as separator after the ID.
- Detect `{joomgallerycat:ID ...}` category tags exactly like `{joomplucat:ID}` (all images of that category count as used in the article).
- Task log line "Image URLs in article texts: N references (image ID (article ID): ...)", also in dry run, to verify the URL detection.
- The article field of the task now uses the standard Joomla article selector (Select / Create) instead of a plain ID field. Existing tasks with an ID keep working.
- If the selected article has no `<div id="crossref">` placeholder, the list of unused images is added at the end of its introtext on a real run (with backup). A dry run only logs that it would be added.
- The single backup option is split into two: "Backup image descriptions" (`backup`, only shown when the backlinks are updated) and "Backup article / unpublished images" (`backup_unused`, for the list article / publish state). Tasks with the old `backup` setting keep using it as fallback.
- Option "Text in front of the article links" (`used_in_text`): the "Used in:" text in the image descriptions is configurable. Placeholder `{links}` (or `%s`) for the comma separated links, otherwise the links are appended after the text. Empty = default of the site language.
- Option "Update 'Used in' backlinks" (`update_descriptions`, default on): updating the "Used in" block in the image descriptions is now optional.
- Choice "Unused images" (`unused_action`) for what to do with images that are not used anywhere: *Write list in article* (default, previous behaviour) or *Unpublish images* (unpublishes currently published unused images in JoomGallery, not re-published automatically; with backup the old state is stored in `#__bildnachweis_bak` with type `bild_pub`). Tasks without this setting behave like *Write list in article*. The "Used in" backlinks in the descriptions are always updated. A dry run only logs what would happen.
- The article field is only shown for *Write list in article* and is optional there: without an article no list is written, which is no longer an error (log: "No article selected, list of unused images skipped.").

### Changed
- README: the task must first be created via System → Scheduled Tasks and then appears in JoomGallery → Tasks; the `<div id="crossref"></div>` placeholder is explained; new detection rules documented.
- Task description and article field texts (en-GB, de-DE) updated; the "article missing" log message now says the article was not found.
