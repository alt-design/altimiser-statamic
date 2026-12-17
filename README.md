# Altimiser for Statamic

Applies Altimiser's approved changes to a Statamic site. It implements the [receiver protocol](https://github.com/alt-design/altimiser/blob/main/docs/receiver-protocol.md), so it is one possible receiver rather than the only shape one can take.

The two repositories do not depend on each other. Each is held to the written protocol rather than to the other's implementation, which is what lets a receiver in another language be written against the same document.

## Installing

```bash
composer require alt-design/altimiser-statamic
php artisan vendor:publish --tag=altimiser-config
```

Set a secret. Anything without one is rejected, so an unconfigured install is inert rather than open.

```
ALTIMISER_SECRET=<a long random string>
```

Then connect the site from the Altimiser end with the same secret:

```bash
php artisan altimiser:connect https://example.com https://example.com/!/altimiser <secret>
```

## Who can use the queue

The review queue page, its dashboard widget and its navigation item need the "Use the Altimiser queue" permission, found under the Altimiser group when editing a role. Super users have it automatically. Any other role that uses the queue must be granted it.

This changes behaviour for existing installs. Before this permission existed, every control panel user could see the queue, so editors who use it today will lose it until their role is updated. Nothing grants it automatically, and the role still needs "Access the Control Panel".

The permission decides who sees the page, the navigation item and the widget. Nothing in the queue is shown until the person connects their own Altimiser account from the Altimiser page. Until then they see a Connect button and no queue. What they can do once connected is decided by their account's role in Altimiser (Agency or Client), which the agency sets.

The counts on the widget and the navigation badge are hidden until the person connects as well. Disconnecting forgets the connection here only. Altimiser keeps honouring it until it expires (twelve hours for an agency account, thirty days for a client) unless the agency removes the account's access to the site, which ends it on the next click.

## What it changes

**Content.** Entry fields, resolved by matching the value Altimiser saw in the rendered page against the entry's field values. No per-site configuration is needed when the value appears in exactly one field, which is the usual case. When two fields hold the same string, `altimiser.fields` breaks the tie; when the tie cannot be broken the change is reported as `ambiguous` rather than guessed at.

**Only ever a field the check was given.** `altimiser.fields` is not a preference order, it is the whole set of fields a check may write to. A value matched in any other field means the page rendered it from somewhere that is not ours to edit, and the answer is a per-page override in the first empty field the check does own.

That rule exists because of the meta title. Alt SEO's title default is commonly `{title}`, so the `<title>` a scan reads back is the entry's own title, character for character. Matching on value alone picks the `title` field, and a meta title rewritten for a search result is not the name of the page: writing it there renames the page in the menu, in every listing, in the breadcrumbs and in the control panel. So `fields.title` lists the SEO fields and never `title`, and a meta title with nowhere of its own to go is written as `alt_seo_meta_title` on that entry instead. `fields.h1` still points at `title`, because an H1 genuinely is the page's name.

For a value that was missing entirely there is nothing to match on, so it falls back to the first field in `altimiser.fields` that the blueprint defines and that is currently empty. It will never overwrite a field that already has content this way.

**Structured data.** Alt SEO ships an `alt_seo_schema` field and runs Antlers over it before rendering, so a JSON-LD block written once across a collection stays per-page once the variables resolve. That makes schema a content change rather than a template edit, which is why it goes through the same applier as a meta description: it matches on the value the scan saw, refuses to overwrite anything already there, and Statamic's own git subscriber commits it. Invalid JSON logs to the console and renders nothing, so the failure mode for markup a model wrote is a page without markup rather than a page with broken markup. The block is written once into the collection's `inject` rather than into every entry, so entries published later inherit it and an entry with its own value keeps it. The blueprint is not touched, so Alt SEO keeps adding its own tab. `pages` is excluded by default, because entries there share a template and nothing else. A collection that already has a default, injected or in its blueprint, is left alone. `GET /health` reports, for each collection, the URL sections its published entries sit under and whether its structured data is written this way, so Altimiser can put a collection's pages on one card even where its route starts with a variable.

**Completing structured data a page already has.** A page whose markup is valid but has no image, author or logo gets those properties added to the block it already has, rather than a new block. Altimiser sends only the properties to add and the node they belong to, because what a scan reads is the markup with this page's values in it, and what is stored is the template they came from. They go into the entry's own `alt_seo_schema`, or into the collection's `inject` where the page takes its markup from there. A value already set is never replaced. Each addition is rendered for the page first: one that comes out blank, such as the image of an article that has none, is left out, and one that would break the JSON is refused. Markup that a template or a blueprint default builds, or that has a loop or a conditional in it, is reported as a skip for a developer. The whole block before and after is returned, so a revert puts back what was there. The checks are listed in `markup_checks`, and like new structured data they are only advertised where `alt_seo_enable_schema` is on.

To fill a value that differs from page to page, the markup has to name the field holding it, so `GET /health` also reports, for each collection, the fields that render to one plain value and the variable for each, such as `feature_image:permalink`. It reports what the fields are called and never what is in them.

**Lists in structured data.** A page listing a collection's entries, such as a team page or an article index, should loop over the collection rather than carry a list typed out, so `GET /health` reports each collection with a route and whether a loop over it will render. Alt SEO runs the schema field through Antlers as untrusted content, and Statamic refuses the collection tag there unless the site allows it. A refused loop renders an empty list rather than an error, so Altimiser only writes loops over collections reported as loopable. To allow them, add this to `config/statamic/antlers.php`:

```php
'allowedContentTags' => ['@default', 'collection:*'],
```

Naming collections instead (`'collection:partners:*'`) keeps the others out of reach of every Antlers enabled content field.

**Globals in structured data.** `GET /health` also reports each global set's single line text fields with their values, so a telephone number or an address in the markup can be `{{ contact:telephone }}` rather than a copy that goes stale when the office moves. Only single line text is reported, since a line break breaks the JSON string it lands in. Altimiser passes a model only the values already shown on the public pages it is describing. A global needs nothing allowing, because a variable is not a tag.

It needs `alt_seo_enable_schema` turned on, which is what swaps in the blueprint variant carrying the field. `GET /health` reports what this site's Alt SEO can do, and the check is withheld from the advertised list when it cannot do it. Offering a check with nowhere to write would mean Altimiser spending a model call per collection generating markup and then refusing every one of them at the last moment. It reports the reason too, so the answer to "why is there no structured data" is a line in the queue rather than an investigation.

**Templates.** Two routes, and which one a finding takes depends on whether the element is written out or built from variables.

The **literal patcher**, here in the receiver, handles elements written out in the template as plain HTML: adding `loading="lazy"`, switching a lazy above-the-fold image to `eager`, appending `display=swap` to a Google Fonts URL. It fires only when the literal Altimiser reported appears in exactly one template, exactly once. It is exact, free and repeatable, so it always gets first refusal.

On a real content-driven site it rarely fires. An image rendered as `<img src="{{ hero:url }}">` contains no literal to search for, and that is the common case rather than the exception. Anything it cannot place is reported as `no_match` with the reason, and belongs to the agent instead (see below).

Two templates writing out the same element is reported as `ambiguous` with both files named, rather than one of them being picked. That is usually a partial somebody copied instead of including.

**Alt text for an image outside the asset library**, such as a logo in `public/img`, goes through the literal patcher too, since there is no asset to hold it. It is placed by the image's `src`, never by a class alone, because a class shared by a card partial would put one image's description on every card. The tag must also carry the class the scan reported, so a decorative copy of the same file in another template is left alone, and it goes only on a plain `<img>` tag whose alt is not built from a variable. Braces and `@` are written as HTML entities along with the usual escaping, so Antlers or Blade syntax in a suggestion is shown rather than run, and alt text an editor has changed since the scan is left alone with `value_changed`.

Set `ALTIMISER_PATCH_TEMPLATES=false` to drop template handling entirely and never touch a file.

`h1.missing` is deliberately not on the template list. A page with no heading needs one written, which means deciding what it says, and the only place that decision can be made safely is with the whole repository open. Offering it here is how a page title once got written into a partial shared with four other pages.

**Links between pages.** Where a page already names another page in its own words, `link.opportunity` turns the first mention into a link to it. No words are added or reworded, so nobody needs to rewrite the sentence around the link. Altimiser sends the words as `target.anchor` and the destination as a root relative `target.href`.

The receiver looks through the entry's prose in the order it is stored: Bard fields, Markdown fields and textareas, including those inside page builder sets, Bard sets and grids. The title, the slug, the SEO fields and plain text fields are never touched, since they are labels rather than prose. Matching ignores case and only takes whole words, so "loft conversion" never links half of "loft conversions". Bard gets a link mark on the words, Markdown gets a Markdown link, and a textarea or Bard saved as HTML gets an `<a>` tag. Mentions inside a tag or an image are passed over.

Where the first mention is already a link to somewhere else it is refused as `already_linked` rather than passed over, because somebody chose that link and linking a later mention would put two destinations on one name. Words that are not in the entry at all, usually because a template or a global renders them, are refused as `mention_not_found`. A mention already linked to the right page comes back as already applied.

A revert is the same change with its values swapped. When `suggested_value` is the anchor itself, the link is taken off and the text either side is joined back up, so the content is what it was before. The entry is committed like any other content change. `GET /health` lists `content.link` among its capabilities and `link.opportunity` among its checks.

A revert of a change that filled an empty field arrives with `revert` set to true and an empty `suggested_value`. The field is removed, so an entry or asset has no value rather than an empty one (a localisation goes back to inheriting its origin's value), provided it still holds what `current_value` says Altimiser wrote. `GET /health` lists `content.clear` among its capabilities. An empty `suggested_value` without `revert` is still refused.

**Static caching.** A template edit is a file write, and Statamic only clears its static cache when content is saved. Left alone, a site on half or full measure caching would go on serving the unpatched page until the cache expired, and the scan Altimiser runs to confirm a fix would read that copy and hand the fix back as one that did not land. So whenever a request applies something, a batch of changes or a patch, the receiver empties the static cache once at the end. A dry run never does, and on a site without static caching it does nothing.

## Drafts from content ideas

```
POST /!/altimiser/drafts
```

Altimiser suggests pages to write from the searches a site appears in, and writes a first draft of one from the business's own answers. This endpoint saves that draft as an **unpublished** entry, so an editor finishes it in the control panel and nothing reaches the site until somebody publishes it. Gaps the draft could not fill stay in the text as `[GAP: ...]`, so they cannot be missed.

A new page goes into the collection Altimiser names. A draft that expands an existing page goes beside it, in the same collection with the same blueprint and a slug ending in `-draft`, because writing into the live entry would publish the draft the moment it was saved on a site without revisions.

The body goes into the field an editor would write the page in: a Bard field, then a Markdown field, then a text set in a page builder (one row is added, in the set holding a Bard or Markdown field), then a textarea called something like `content` or `body`. Bard content is converted by that field's own configuration, so it is what typing it would have produced. The title, the slug and the SEO fields are never used for the body, and a blueprint with nowhere suitable is refused with the reason rather than given a field it does not have. The meta description goes into the first field from `altimiser.fields.meta_description` that the blueprint has.

The idea is recorded on the entry as `altimiser_idea`, so sending the same idea again rewrites its draft instead of adding a second one, but only while it is unpublished. A published draft is refused and left alone, and so is one whose file has changes nobody has committed. The entry is committed like any other change Altimiser makes. `GET /health` lists `content.draft` among its capabilities, which is how Altimiser knows an install can take drafts.

A draft can carry up to four images, each already saved through `POST /assets` and named by its asset id. The featured one goes into the blueprint's image field (`featured_image`, `image`, `hero_image` and similar, or any assets field with image in its name, as long as it draws on the same container) and into Alt SEO's `alt_seo_social_image` where the blueprint has that field. Each body image goes directly under the `##` heading it belongs to: as an image in a Bard field with an image button, as a Markdown image in a Markdown field, and otherwise as `[IMAGE: file-name.jpg]` for an editor to place from the asset library. Nothing is refused for want of somewhere to put an image; the response's `message` says where it is instead. Photos the business has to supply arrive in the text as `[IMAGE GAP: ...]`. `GET /health` lists `content.draft_images` wherever it lists `content.images`.

Sharing images arrive as two checks, once the image is saved through `POST /assets`. `social_image.site` sets Alt SEO's default sharing image for the whole site (`alt_seo_social_image_default`, written where Alt SEO reads its settings: `content/alt-seo/settings.yaml` before Alt SEO 1.7 or Statamic 6 addon settings, otherwise `resources/addons/alt-seo.yaml`, created from the old file if missing, with every other setting kept as it was. A site holding Alt SEO settings in the database, or somewhere this receiver cannot identify, is skipped with `settings_in_database` or `settings_store_unknown`), and `social_image.page` sets one entry's own `alt_seo_social_image`. The image must be in the container Alt SEO reads from, or the check is skipped with `wrong_container` (site) or `no_field` (page). A default somebody already chose is skipped with `default_present`, and a page image that has changed is skipped with `value_changed`. A revert puts the earlier image back, or clears the field when there was none. `GET /health` lists `content.social_images` only where Alt SEO is installed, its settings are in a file this receiver can write, and `content.images` is listed.

## Images from the image tool

```
POST /!/altimiser/assets
```

Altimiser makes images for a site with Google's Gemini model. This endpoint saves one into the site's asset library, and returns the asset's id, which later drafts and social images use to name it. The image is stored exactly as it arrives. Google's images carry a signed credential bound to the file's bytes, so it is written through the container's disk rather than uploaded, which would apply the container's source preset and discard it.

Files go in `altimiser/` in the container named by `ALTIMISER_ASSET_CONTAINER` (default `assets`). Change the folder with `ALTIMISER_ASSET_FOLDER`. If the site has no container of that name but exactly one other, that one is used. With several and no match the image is refused with `no_container`, and so is a private container (one whose disk has no public URL, so the image would be useless) or a local disk that is not writable. `code_writable` plays no part here, because a site whose code is read-only often keeps its assets somewhere that is not. Remote disks are not probed. `GET /health` lists `content.images` among its capabilities only when a container resolves, so Altimiser does not offer images to a site that would refuse them.

The request is checked against the limits in the protocol, and the decoded bytes must be an image of the type named, with a matching file extension, or the image is refused with `not_an_image`. An image over 8,000 pixels on a side or 40 megapixels is refused with `too_large`. If the file or its asset cannot be written, anything half written is removed and the image is refused with `not_saved`, with the reason from the server in the message. The alt text goes into the first field from `altimiser.fields.image` that the asset blueprint has. A blueprint with none still gets the image, and the response says the alt text was not saved.

The image's reference is recorded on the asset as `altimiser_image`, so sending the same image again returns the asset already saved with `status` `existing`, and leaves its alt text as the site now has it. A file name already taken by a different image gets `-2`, `-3` and so on before the extension. Where the container's disk is inside the repository, the file and its meta file are committed together as `[BOT] Altimiser: image <filename>`. A remote disk, or one outside the repository, is simply not committed.

## Patches from the agent

The receiver used to ask a model to make the edits the literal patcher could not, one finding at a time, with a dozen files of context. It was the wrong shape for the job. A model given six files and one finding cannot tell that the partial it is editing renders on four other pages, and it has no way to know that the two hundred and thirty eight images with no dimensions are really fifteen images.

That work now happens in Altimiser, in a GitHub Actions run against the client's own repository, where an agent has the whole checkout to read. What comes back is a unified diff, reviewed by a person in Altimiser, and sent here as one request.

```
POST /!/altimiser/patch
```

The body is the patch and a commit message, signed with the same shared secret as everything else. The receiver:

- refuses anything touching a file outside `patch_paths`, which is `resources/views`, `resources/fieldsets` and `resources/blueprints`
- refuses a working tree with uncommitted changes in the files the patch touches
- runs `git apply --check` first, so a patch that will not apply cleanly changes nothing
- applies it and makes one commit, returning the SHA

Nothing partial is ever left behind. The patch applies whole or not at all, and the revert is a `git revert` of one commit, the same as every other change this addon makes.

The receiver holds no model key and makes no model calls of its own for template work. That removes a third-party data transfer from the client's server: template source no longer leaves the site.

## Alt SEO

[Alt SEO](https://github.com/alt-design/Alt-SEO-Addon) is supported directly, and it is worth explaining why it needs to be. Two of its behaviours break naive value matching, and both are the normal case rather than an edge case.

**Inherited defaults.** If `alt_seo_meta_description` is empty on an entry, the addon falls back to `alt_seo_meta_description_default` in `content/alt-seo/settings.yaml`, which every page shares. So a page can render a description that exists nowhere on its own record.

Writing to the shared default would let one approval rewrite hundreds of pages that Altimiser has never looked at. Instead the receiver writes a per-page override into the entry's own empty field, exactly as an editor would in the CP. The blast radius is one page, and the result is flagged `inherited`.

Because the entry field is legitimately empty in this case, the value-changed guard is relaxed for it, but only to write into a field that is empty, so nothing can be overwritten.

**Substituted variables.** Alt SEO expands `{title}`, `{site_name}` and `{description}` at render time, so a field storing `{title} | {site_name}` renders as `About | Acme Ltd` and never equals what was scanned. The receiver runs the same substitution before comparing, which lets it identify the right field. Writing then replaces the pattern with a literal for that page, and the result is flagged `flattened_template`. A field holding the value verbatim always wins over one that only matches after substitution, since writing to it discards nothing.

The addon's handles are already in the default `altimiser.fields` config, ahead of the generic ones, so an Alt SEO site needs no configuration.

**Not handled:** `alt_seo_noindex` and `alt_seo_nofollow` are toggles rather than text and no check currently targets them, and the hard-coded final fallback (`{title} | {site name}` when nothing at all is set) resolves through the inherited-override path like any other inherited value.

## Version control

Template edits are committed, one commit per change.

**Content needs nothing from us.** Statamic Pro's own git automation listens for `Saved` events, and `$entry->save()` fires them, so on a site with `STATAMIC_GIT_ENABLED=true` every meta description change is already committed. Statamic tracks content and config, not views, which is why templates are handled here.

**Templates require a clean tree.** Before editing, the receiver checks that the specific file has no uncommitted changes, and refuses with `git_dirty` if it does. That work belongs to somebody and it is not being swept into an automated commit. The check is per-file, so an unrelated dirty file elsewhere does not block anything. A site that is not a git working tree gets `git_unavailable` and its templates are never touched.

**Commits use the `[BOT]` prefix**, which is the convention Statamic suggests and which Forge Quick Deploy can be configured to skip. That matters: the receiver pushes its commit back to the repo, and without the prefix that push would trigger a redeploy of the site that just made the change. With it, the fix reaches the repository and is picked up by the next real deploy instead of being overwritten by it.

Identity is passed per commit (`git -c user.name=...`) because the web user on a deployed site usually has no `~/.gitconfig`, which would otherwise make every commit fail.

**A commit that fails rolls the file back.** An edit we could not commit is an untracked change nobody asked for, so it is restored rather than left for someone to find later. A push that fails is not rolled back, since the commit exists locally, but the result reports `pushed: false` so Altimiser can tell you.

Each edit is one commit, so undoing one is `git revert <sha>`. The SHA comes back on the change's `location`.

| Variable | Purpose |
| --- | --- |
| `ALTIMISER_GIT` | Master switch. Off means templates are edited without version control. |
| `ALTIMISER_GIT_PUSH` | Whether to push after committing. Off means edits do not survive a deploy. |
| `ALTIMISER_GIT_REMOTE` / `ALTIMISER_GIT_BRANCH` | Defaults to `origin` and whatever branch is checked out. |
| `ALTIMISER_GIT_MESSAGE` | Defaults to `[BOT] Altimiser: :check on :url`. Keep the prefix. |
| `ALTIMISER_GIT_AUTHOR` | Commit author, `Name <email>`. |

## Read-only sites

A site can run from a read-only image: the app folder cannot be written, there is no git working tree, `storage/` is scratch space that is wiped on restart, and content and users are in the database. Two things follow.

**Connections move to the database.** When Statamic's users repository is the eloquent one (checked on the repository Statamic has bound, so a site's own subclass counts), connections are kept in the `altimiser_connections` table instead of the file. The entries are the same encrypted strings. Sites with their users in files keep the file exactly as before, and do not get the table: the migration is only registered when users are in the database. `ALTIMISER_CONNECTIONS_STORE` forces `file` or `database`; the default is `auto`.

To move a site: update the addon, run `php artisan migrate` as part of the normal deploy (the migration ships with the addon and needs no update script), then optionally run `php artisan altimiser:import-connections` once to copy connections made before the move. The command skips users who already have a row, drops expired entries, never deletes the file and can be run again. Without it, people simply connect again. Until the table exists, nobody on such a site appears connected, and connecting fails with a message to run `migrate`.

**Fixes that write code are not offered.** Where the template folders, the patch folders (`patch_paths`, which include blueprints and fieldsets) or `public/robots.txt` cannot be written, Altimiser is not told the site can apply the template checks, the robots checks or an agent patch, and `template.patch` leaves the capabilities. `GET health` reports what was found under `code`. A change that arrives anyway comes back `skipped` with reason `code_read_only`, never an exception. Content, link and alt text fixes are untouched: they save through Statamic, which follows the site's driver, and nothing is committed where there is no file on disk or git is off.

This is detected from the filesystem. `ALTIMISER_CODE_WRITABLE=false` forces it off and `true` forces it on. Switching git off does not withhold these fixes by itself: it is a deliberate choice to edit without commits, and sites that do so are not read-only.

## In the control panel

Point the addon at Altimiser:

```
ALTIMISER_URL=https://altimiser.example.com
```

That adds **Altimiser**, under a rocket, to the Tools section of the sidebar. The page is the review queue and
nothing else: the queue carries its own heading and figures, so a second set around the frame would
only compete with them.

The sidebar entry carries a count, the way **Updates** does. It uses Statamic's own `ui-badge` with
the props their `UpdatesBadge` passes (amber, small, pill), rather than classes of our own that
would match today and drift the first time they restyle the panel. It is the only thing in the
control panel that says there is work waiting without somebody going looking for it. It counts what is
actionable, not skipped and not yet approved, so it reaches zero when the queue has been worked
through. The obvious alternative, everything this receiver could act on, never would, and a badge
that never clears is one people learn to stop seeing.

Those counts are cached for `ALTIMISER_SUMMARY_MINUTES` (default 5). The badge is read on every
control panel page, and without a cache each one would wait on a cross-network request before
rendering.

There is also a dashboard widget if you want the count on the front page. Statamic's dashboard is an
explicit list, so it has to be named in `config/statamic/cp.php`:

```php
'widgets' => [
    ['type' => 'altimiser', 'width' => 100],
    // your existing widgets
],
```

### How access works

The link is signed here, server side, with the same shared secret used for everything else, and it
expires (`ALTIMISER_LINK_MINUTES`, default 30). Nothing usable reaches the browser: the URL carries
only a signature. The control panel user's email is inside the signed payload, so Altimiser can
record who approved what, and the page sits behind the control panel's own authentication.

The counts come from a single signed server-to-server request. It is the only inbound direction in
the protocol, it is read-only, and it fails quietly: an unreachable Altimiser costs you the numbers,
not the page.

### Connecting your Altimiser account

Reviewing and approving fixes needs nothing beyond the permission above. Developer work in Altimiser (asking the agent for a diff, applying a patch to the site's templates, retrying a fix the receiver refused) is kept to people with an Altimiser account, which means agency staff. Everyone else sees those screens read only.

A user with the permission who is not connected sees **Connect your Altimiser account** above the queue. It sends them to Altimiser to sign in and approve, then back to the control panel. From then on their review links carry a second signature made with a token Altimiser issued to them, which is how Altimiser knows the person holds an account.

A connection lasts twelve hours. After that the link to connect again appears, and for someone already signed in to Altimiser it is one click. **Disconnect** forgets the token here straight away. Altimiser is not told, and the connection lapses when it expires.

The token is kept per control panel user, encrypted with the application key, in `storage/app/altimiser/connections.json`, or in the `altimiser_connections` table when the site's users are in the database (see Read-only sites). The file is outside `content/` and the users folder, so it is not committed, and neither is in the cache, so clearing the cache does not disconnect anyone. It is never sent to a browser: a link carries only a signature made with it. Keep `storage/app` out of git, as a Laravel install does by default.

The control panel has to be served on the site's own address (scheme, host and port), because Altimiser only sends the person back to that origin. The control panel's session cookie must not be `SameSite=strict` (`SESSION_SAME_SITE`, which is `lax` by default), or the return from Altimiser loses the state and connecting fails every time.

### The embedded frame

Altimiser returns `frame-ancestors` naming only this site's origin, so nothing else can frame a
client's data.

**Embedding across origins needs the session cookie to survive a third-party context**, which means
HTTPS on both ends. Altimiser sets `SameSite=None`, `Secure` and `Partitioned` for embedded requests
automatically, but a browser with third-party cookies fully blocked may still refuse. Every page
therefore carries an **Open in a new tab** link that always works, and says so underneath the frame
if it comes up blank. Worth checking in Safari specifically before you rely on the embed with a
client.

## The safety rule

A scan is a snapshot. Between scanning and applying, an editor may have rewritten the very field Altimiser wants to change.

Every change carries the value the scan saw. If what is on the site no longer matches, the change is skipped with reason `value_changed`. Nothing is overwritten on the basis of stale information.

## Configuration

| Key | Purpose |
| --- | --- |
| `secret` | Shared secret for request signatures. Empty disables the receiver. |
| `route_prefix` | Where the endpoints mount. Defaults to `!/altimiser`. |
| `link_minutes` / `summary_minutes` | How long a review link stays valid, and how long the sidebar badge caches its count. |
| `patch_templates` | Whether template files may be written to at all, by the literal patcher or by a patch from the agent. |
| `patch_paths` | Where a patch from the agent may write. Reaches further than `template_paths` because a heading the agent cannot promote without an option to promote it is a field that has to exist first. Falls back to `template_paths` when unset. |
| `template_paths` | Directories searched for templates, relative to the app root. |
| `content_checks` / `asset_checks` / `file_checks` / `template_checks` | Which applier handles which check. |
| `fields` | Candidate field handles per check group. |
| `batch_size` / `time_budget` | How much one request will attempt, by count and by seconds. Set `time_budget` below the web server's own timeout. |
| `code_writable` | Null detects whether the template, patch and robots paths are writable. True or false overrides it. Unwritable code means the code-writing checks are not offered. |
| `connections.store` | `auto` follows the site's users repository, `file` or `database` forces it. |
| `assets.container` / `assets.folder` | Where images from the image tool are saved: the asset container's handle (`ALTIMISER_ASSET_CONTAINER`) and the folder in it (`ALTIMISER_ASSET_FOLDER`). |
| `git.*` | Commit and push behaviour. Every change ends up in a commit: entry and asset saves fire Statamic's own git subscriber, and whatever it has not committed by the time the save returns is committed here instead. |

## Releasing

Publish a release on GitHub with a tag such as `v0.9.2`. The Update sites workflow then opens a pull request on every site listed in `.github/workflows/update-sites.yml`, changing only the receiver's entry in the lock file. A site whose constraint does not allow the new version (`^0.9` will not take `v0.10.0`) is left alone and named in the run's summary. Running the workflow by hand rolls out the newest release each site's constraint allows, and opens nothing for a site already on it.

Every pull request links to the release notes, so put anything a site has to do by hand there: a key to add to a published `config/altimiser.php`, or reconnecting the site from Altimiser so it advertises a new check.

Add a site to that list when it is onboarded. The workflow signs in with the `SITES_TOKEN` repository secret, a fine-grained token with read and write access to contents and pull requests on the site repositories. If the token is limited to selected repositories, add the new site to it as well.

## Testing

```bash
composer install
./vendor/bin/pest
```

Testbench provides a container and a config array, and that is all these tests need. The addon's service provider is deliberately never registered: it extends Statamic's own, so booting it would drag a CMS in to exercise classes that take plain arrays and strings. What is under test is the applying logic, not how Statamic discovers it.

`ChangeRequestHandlingTest` is this package's half of the protocol. A protocol-shaped payload, signed the way the document describes, travels through verification and dispatch and lands as a real edit to a real file, with nothing imported from the central service. `SignatureTest` computes the HMAC from the protocol description for the same reason. Together they are what any receiver has to prove, in any language.

`EditValidator` is the one to read first if you are reviewing this for safety: every rule that stops a model's output reaching a client's template is there, and each has a test that proves the file is left untouched when the rule fires.

`ContentApplier`'s git behaviour is covered against a stub entry, which is why `ContentResolver::find()` returns `?object` rather than `?Entry`.

`AssetApplier` and `TemplateLocator` are the exceptions: their Statamic glue (`Asset::findByUrl`, `$entry->template()`, `$asset->set()->save()`) is not covered and would need a booted CMS to exercise properly. Both are deliberately thin for that reason.
