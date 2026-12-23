# Reference

## How the status is decided

Every template, template part and global styles post saved in the Site Editor for the active theme is an item. Customized plugin templates (such as WooCommerce's) and the empty global styles post core creates when the Site Editor opens are left out.

| Status | When |
| --- | --- |
| `theme-changed` | The theme file changed after the database copy was saved. The site ignores the newer file |
| `customized` | Changed in the Site Editor, and the theme file has not changed since |
| `db-only` | No theme file behind it, such as a custom template made in the Site Editor |
| `identical` | The database copy shows the same as the theme file. Safe to reset |

How it is worked out:

1. Each time a template, part or global styles are saved, Block Theme Ops stores a **snapshot** of the theme file (its contents and a hash) in post meta. When the file's hash later differs from the snapshot, the theme changed after the edit.
2. While the file differs from the snapshot, saving again in the Site Editor keeps the old snapshot. The new save does not bring in the theme's changes, so the warning stays until someone resets or keeps the item.
3. **Customizations from before the plugin was active** have no snapshot. For those the dates decide: a theme file newer than the database copy is `theme-changed`, marked **probably**. The first check after activation stores a baseline snapshot, so every later change is certain.
4. **Identical** compares what the markup shows, not its formatting: whitespace, attribute order and the `theme` attribute the Site Editor adds to template part blocks are ignored.
5. **Global styles** are a layer of values on top of theme.json, not a copy of it. They count as `theme-changed` only when the theme changed a value the user changed too, and as `identical` when every value they set equals the theme's.

Templates and parts are looked up in the active theme first, then in its parent, in `templates/` and `parts/` (or the older `block-templates/` and `block-template-parts/`). Global styles compare against the active theme's theme.json, or the parent's when the child has none.

## Reset, undo and keep

- **Reset** deletes the database copy of a template or part, or empties the global styles layer, so the theme file takes over. A backup goes into a private `bto_backup` post first. Items without a theme file cannot be reset.
- **Undo** (in the list under the items on the main screen) puts the copy back with its original post ID, theme, area and snapshot, for 30 days by default (`block_theme_ops_backup_days`). It refuses when someone customized the item again since the reset, or when the same database copy is back already, say through an undo in an activity log. The Undo list says which one up front, instead of offering Undo.
- **Keep** marks the copy as wanted. It drops out of the list, the notice, Site Health and the email until the theme file changes again. **List again** undoes it.

## Merge a theme update

**Merge theme changes** (on an item whose status is `theme-changed`) combines the theme's new version with the Site Editor copy, so you get the theme's fix without losing your change. Reset throws your change away and Keep ignores the theme's. Merge keeps both where it can.

The three versions are:

- **base**: the snapshot of the theme file, taken when the database copy was saved
- **ours**: the database copy
- **theirs**: the theme file now

Each is read with `parse_blocks()` and compared block by block. Blocks have no IDs, so they match by name and attributes first (identical blocks, in order), then by name between blocks that matched, then by name and attributes anywhere. The `theme` attribute that the Site Editor adds to template part blocks, attribute order and whitespace are ignored.

| What happened | Result |
| --- | --- |
| Only the theme changed, added or removed a block | The theme's version is used |
| Only the site changed, added or removed a block | The site's version is kept |
| Both made the same change | That change |
| Both changed the same block differently | A **conflict**: keep this site's version or use the theme's |
| One removed a block the other changed | A conflict: keep it removed, or bring the changed block back |
| Both moved blocks into different orders | A conflict on the order |
| Different blocks changed in the same group | Merged inside the group, the group's own settings from whichever side changed them |

If only one side reordered blocks, that order is used. A block both sides changed is one conflict for the whole block, not a text merge inside it, because a text merge could produce markup that no longer matches its attributes.

The merge screen shows what merges on its own, a choice for each conflict (the two versions side by side), the result **rendered** in a sandboxed frame, and the markup before and after. **Merge** stays off until every conflict has a choice, and applies only the result you previewed: if the template or the theme file changes in between, it asks you to look again.

Applying takes one backup (kind `merge`) and writes the merged markup. The snapshot becomes the theme file as it is now, so the next theme update merges from there. **Undo** puts the earlier copy and snapshot back for 30 days, and refuses when someone saved the item again since, so it never throws their work away. Only templates and template parts can be merged: global styles are values, not blocks. An item saved before Block Theme Ops was active has no snapshot of the edit, so it cannot be merged and the screen says why.

In the Site Editor, opening such a template or part shows a notice with **See what the theme changed** (the theme's own diff, in a dialog), **Merge** and **Reset**. The notice reads `GET /wp-json/block-theme-ops/v1/drift?type=wp_template_part&slug=header`, which answers only people who can edit that post, and says `drifted: false` to everyone else.

## Merge after a theme update by itself

Off by default. Turn on **Merge a theme update into my changes by itself** on the Settings tab. Right after WordPress updates the active theme or its parent, every template and part the update left behind is merged the same way as the **Merge theme changes** button, but only when the merge has no conflict. An item with a conflict, with no snapshot to merge against, or past the limit is left alone and keeps its alert.

Each merge keeps its own backup. The update also leaves one record, listed on the main screen under **Merged after a theme update** with the items it merged and the items it left for you. **Undo these merges** puts every merged item back as it was, and leaves alone an item someone changed again since. It does not undo the theme update itself. `wp block-theme-ops auto-merges` lists the records and `wp block-theme-ops undo-auto-merge <id>` does the same Undo. Global styles are not merged. The record needs the backups, so it goes when they expire (30 days by default).

## Preview a theme update

When WordPress has an update waiting for the active theme or its parent, a **Theme update** tab appears. **Preview what it would hide** downloads the update package (the address WordPress already holds for it) into the temporary folder, reads only `templates/*.html`, `parts/*.html` and `theme.json` from it, deletes the download, and compares them with each Site Editor change the way Merge does. Nothing is installed or changed. It is the same on the command line (`wp block-theme-ops preview-update`) and as the read-only `block-theme-ops/preview-theme-update` ability.

Per item the result is one of:

| Result | Meaning |
| --- | --- |
| Merges cleanly | The update changes the file. The site would keep ignoring it, but a merge has no conflicts |
| Needs your choice | Both the update and your copy changed the same block |
| Hidden, cannot merge | There is no copy from the time of your edit, so the sides cannot be told apart |
| Your value wins / Comes through | Global styles: the update changes a value you changed too, or only values you left alone |
| File removed | The update takes the file out of the theme. Your copy keeps being used |

Items the update leaves alone are only counted. Only items the person may edit are named. Zip files, paths and sizes are checked as for an import, and the download needs the zip extension. Some themes need a licence before WordPress gets a package address: those cannot be previewed.

## Checks and alerts

The theme files are checked right after WordPress updates or replaces the active theme or its parent (`upgrader_process_complete`; on a network, every other site that uses the updated theme is asked to check within a minute), once a day by WP-Cron for deploys that bypass WordPress, and on `wp block-theme-ops check`. Items that went `theme-changed` since the last check, and are not kept, raise:

- a notice for everyone with the capability on the Dashboard, Themes, Site Editor and Updates screens (`block_theme_ops_notice_screens`), and a count on the Block Theme Ops menu, until they are reset, kept or dismissed
- a Site Health recommendation
- an email to the site admin, when turned on under **Settings**

Each item is reported once per change of its file.

## Export

The zip and the pull request hold the items as theme files, by path inside the theme:

| Item | File |
| --- | --- |
| Template | `templates/<slug>.html`, without the `theme` attribute on template part blocks |
| Template part | `parts/<slug>.html`, the same way |
| Global styles | `theme.json`: the active theme's theme.json with the changes merged in. Lists such as palettes are replaced whole, as core does |

The zip puts them in a folder named after the theme. The pull request puts them under the **theme folder in the repository** you set, as one commit on a new branch (`block-theme-ops/<theme>-<date>-<time>`), through the GitHub API: read the base branch, create a tree and a commit, create the branch, open the pull request. The description lists each item, its file, its status, who last edited it and when.

The token comes from, in order: the `BLOCK_THEME_OPS_GITHUB_TOKEN` constant, an environment variable with that name, or the one saved on the settings screen. A saved token is encrypted in the database and never shown again. Until a repository and a token are set, **Open pull request** stays disabled, with a link to the settings. Use a fine-grained token for the one repository, with read and write access to **Contents** and **Pull requests**.

## Import

**Import** on the Block Theme Ops screen moves Site Editor changes from one site to another, say staging to production.

1. On the first site, **Download zip** (or `wp block-theme-ops export --zip=<file>`). Besides the theme files, the zip holds `block-theme-ops.json`: the site address, the slug of every navigation menu the markup points at, the address of every media file it uses and the area of each template part.
2. On the second site, upload the zip on the **Import** tab. Nothing is written yet. A plain zip laid out like the theme (`templates/*.html`, `parts/*.html`, `theme.json`, with or without a folder around them) works too.
3. The preview lists every item: `new` (no database copy here, and the zip differs from the theme file), `changed` (this site has a database copy and the zip differs), `identical` (nothing to write) or `other-theme`. A changed item that this site also customized is flagged **Overwrites a change made here**, is not ticked for you and shows a second diff, the theme file against the zip. Choose items and press **Import selected items**.
4. Apply writes the database copies of templates, template parts and the global styles. For global styles only the values that differ from this site's theme.json are written, over the ones already there. Everything it overwrites is saved in one backup, and **Undo** puts all of it back for 30 days. An item that someone changed again since is left alone and listed. If a write fails, everything written before it is put back.

What differs between sites is mapped, not copied:

| In the markup | What happens |
| --- | --- |
| Navigation menu ID (`ref`) | Mapped by slug to the menu of that slug here. A menu that does not exist here loses its `ref` and is listed, never pointed at another menu |
| Media ID (`id`, `mediaId`, `logo`, and `wp-image-<id>`) | Mapped through the media address to the attachment with the same path in the uploads folder. Media that is not here loses the ID and is listed. The address stays |
| Site address | Every occurrence of the other site's address, also in JSON-escaped form, becomes this site's address |

A zip for another theme is refused. A child theme and its parent (either way) are allowed after a checkbox says so.

The zip is only read as text. Paths with `..`, absolute paths, symbolic links, anything that is not `templates/<slug>.html`, `parts/<slug>.html`, `theme.json` or the manifest, files with PHP tags, markup that is not block markup (loose HTML outside blocks, unclosed blocks), non-UTF-8 files and zip bombs are skipped and listed. Nothing is unpacked to disk, included or run. The limits are filterable (`block_theme_ops_import_max_files`, `_max_file_size`, `_max_size`, `_max_ratio`). Importing needs `edit_theme_options` (`block_theme_ops_import_capability`), and each item is also checked against the post it writes.

## Locks

Locks stop Site Editor saves of templates that are deployed from your theme repository.

**Change requests.** When a lock refuses a save of a template or a template part, the edit is not lost: it is kept as a change request, and the refusal says so. Nothing is applied to the site. On the **Locks** tab a developer sees each request with a diff against what the site shows now, and can open a GitHub pull request with the edit (using the repository set under Settings) or dismiss it. One person has one open request per item, the newest edit replaces an older one, and the oldest are dropped past the limit. `wp block-theme-ops requests`, `request-pr <id>` and `request-dismiss <id>` do the same from the command line. Requests hold the user ID of the person who asked, which the privacy export and eraser cover. Edits of the global styles and navigation menus are refused as before and not kept.

- Lock single items on the **Locks** tab (`templates/<slug>`, `parts/<slug>`, `styles`), or everything that has a theme file. Templates made only in the Site Editor have no theme file and stay open.
- A locked item is refused on the REST routes the Site Editor saves through (`/wp/v2/templates`, `/wp/v2/template-parts`, `/wp/v2/global-styles`, and a locked item's `/wp/v2/navigation`, also autosaves and revisions) with a 403 `block_theme_ops_locked` error, the message and an optional link in its data. The Site Editor shows a notice when someone opens a locked item.
- Locks are enforced on the environments you tick, by the environment type Axle reports (`axle_environment_type`, which starts as `wp_get_environment_type()`). Staging Guard answers that filter on a copy it marks as staging, so a copy of production is free to edit even though core still says production there. Production only is the default. Set `WP_ENVIRONMENT_TYPE` in wp-config.php.
- A **navigation menu** (`wp_navigation` post) that a locked template or part shows, directly or through a template part it includes, is locked with it: its REST route (`/wp/v2/navigation/<id>`) refuses writes and deletes with the same error, and the Site Editor shows the lock notice when the menu is open. Other menus stay open.
- Nobody can override a lock by default. Turn the lock off on the Locks tab, or give a role the `block_theme_ops_lock_override_capability` capability. Managing locks needs `edit_theme_options` (`block_theme_ops_lock_capability`).
- A write from PHP is refused too (`wp_insert_post()` and `wp_update_post()` return 0 or an error, WP-CLI prints the lock message), for the same items, so another plugin or `wp post update` cannot get round a lock. `block_theme_ops_lock_refuse_write` lets a trusted write through. Reset, Import, Merge and Undo of this plugin set the locks aside while they write, so locks never block them. A lock stops new saves; a copy saved earlier stays until it is reset, and Site Health says so.
- It works next to Axle Read-Only Mode: a freeze refuses writes of every kind, a lock refuses these items only, and both answer with a clear error.

## Hooks

| Hook | Type | Use |
| --- | --- | --- |
| `block_theme_ops_capability` | filter | `( string $capability )`. Who may use Block Theme Ops and the abilities. Default `edit_theme_options` |
| `block_theme_ops_post_types` | filter | `( string[] $post_types )`. Tracked types. Default `wp_template`, `wp_template_part`, `wp_global_styles`. Other types are dropped |
| `block_theme_ops_status` | filter | `( string $status, array $item )`. Change one item's status. `db-only` is only allowed for items without a file, and the other statuses only for items with one |
| `block_theme_ops_network_check_limit` | filter | `( int $limit )`. On a network, how many sites a theme update asks to check right away. Default 200, kept between 0 and 5000. 0 turns it off |
| `block_theme_ops_check_after_update` cron event | One check on a site after a network theme update |
| `block_theme_ops_update_preview_updates` | filter | `( array $updates )`. The theme updates that can be previewed, theme folder to `theme`, `name`, `version`, `new_version` and `package`. Default what WordPress knows for the active theme and its parent |
| `block_theme_ops_update_preview_package` | filter | `( string $package, string $theme, array $update )`. The address the package is downloaded from |
| `block_theme_ops_update_preview_timeout` | filter | `( int $seconds, string $theme )`. How long to wait for the download. Default 60, kept between 10 and 300 |
| `block_theme_ops_update_preview_max_size` | filter | `( int $bytes, string $theme )`. Largest package read. Default 64 MiB, kept between 1 MiB and 512 MiB |
| `block_theme_ops_update_preview_ttl` | filter | `( int $seconds )`. How long a preview is kept. Default 30 minutes, kept between 1 minute and a day |
| `block_theme_ops_update_preview_rows` | filter | `( array[] $rows, string $theme )`. The rows of a preview: `key`, `id`, `title`, `type`, `outcome`, `conflicts`, `applied` |
| `block_theme_ops_update_previewed` | action | `( array $result )`. A theme update was previewed. `rows` and `unchanged` |
| `block_theme_ops_check_schedule` | filter | `( string $recurrence )`. How often the scheduled check runs. Default `daily`. Must be a schedule from `wp_get_schedules()` |
| `block_theme_ops_notify_recipients` | filter | `( string[] $emails, array[] $items )`. Who gets the email. Default the site admin email |
| `block_theme_ops_notify_email` | filter | `( array $email, array[] $items )`. `to`, `subject`, `message` and `headers` before `wp_mail()`. An empty subject or message sends nothing |
| `block_theme_ops_notice_message` | filter | `( string $message, array[] $items )`. The admin notice text. Empty hides it |
| `block_theme_ops_notice_screens` | filter | `( string[] $screen_ids )`. Screens that show the notice. Default `dashboard`, `themes`, `site-editor` and `update-core`. Block Theme Ops itself never shows it. An empty list shows it nowhere; Site Health still has it |
| `block_theme_ops_undo_blocked_message` | filter | `( string $message, string $reason, array $backup )`. What the Backups tab and Undo say when a reset cannot be undone. `$reason` is `restored` (the same copy is back already) or `customized` (customized again since). Empty falls back to the default |
| `block_theme_ops_user_name` | filter | `( string $name, int $user_id )`. The name shown for whoever saved, edited or reset an item. Default the display name, `System` when no user was logged in (WP-CLI, WP-Cron, another plugin's undo) or `Deleted user #ID`. Empty falls back to the default |
| `block_theme_ops_backup_days` | filter | `( int $days )`. How long a reset can be undone. Default 30, kept between 1 and 3650 |
| `block_theme_ops_cleanup_batch` | filter | `( int $batch )`. Expired backups one daily run deletes. Default 50, kept between 1 and 500 |
| `block_theme_ops_export_files` | filter | `( array $files, array[] $items, string $context )`. Path => contents before the zip or pull request. `$context` is `zip`, `pr`, `cli` or `ability`. Paths that leave the theme folder are dropped |
| `block_theme_ops_github_api_url` | filter | `( string $url )`. The API address, for GitHub Enterprise Server or a test double. Default `https://api.github.com` |
| `block_theme_ops_github_request_args` | filter | `( array $args, string $method, string $endpoint )`. `wp_remote_request()` arguments of every GitHub call |
| `block_theme_ops_pr_title` | filter | `( string $title, array[] $items )`. Pull request title and commit message |
| `block_theme_ops_pr_body` | filter | `( string $body, array[] $items, array $files )`. Pull request description, in Markdown |
| `block_theme_ops_branch_name` | filter | `( string $branch, array[] $items )`. The new branch. Names Git would refuse fall back to the default |
| `block_theme_ops_git_provider` | filter | `( Provider $provider, Settings $settings )`. Another Git host. Return an `AryanX\Axle\BlockThemeOps\Git\Provider` |
| `block_theme_ops_import_capability` | filter | `( string $capability )`. Who may import, here and in abilities. Default the Block Theme Ops capability. Each item is also checked against its post |
| `block_theme_ops_import_max_files` | filter | `( int $files )`. Most files in an imported zip. Default 200, kept between 1 and 2000 |
| `block_theme_ops_import_max_file_size` | filter | `( int $bytes )`. Largest file in the zip once unpacked. Default 1 MiB, kept between 1 KiB and 16 MiB |
| `block_theme_ops_import_max_size` | filter | `( int $bytes )`. Most the files add up to. Default 4 MiB, kept between 1 KiB and 64 MiB |
| `block_theme_ops_import_max_ratio` | filter | `( int $ratio )`. Largest unpacked-to-packed ratio of a file. Default 100, kept between 2 and 1000 |
| `block_theme_ops_import_ttl` | filter | `( int $seconds )`. How long an uploaded zip waits for review. Default one hour, kept between 5 minutes and a day |
| `block_theme_ops_import_related_theme` | filter | `( bool $related, string $zip_theme, string $active )`. Whether a zip made for another theme may be imported after confirming. Default a child and its parent |
| `block_theme_ops_import_entries` | filter | `( array[] $entries, array $payload )`. The preview of an import: `key`, `type`, `slug`, `status`, `content` and `live` of each item |
| `block_theme_ops_merge_blocker` | filter | `( string $reason, array $item )`. Return text to stop an item from being merged, shown on the item and in the merge screen. Default empty: it can be merged |
| `block_theme_ops_locked_navigation_ids` | filter | `( array $ids )`. Navigation post ID => key of the locked item that uses it. Add or remove menus that locks cover |
| `block_theme_ops_lock_capability` | filter | `( string $capability )`. Who may change locks. Default the Block Theme Ops capability |
| `block_theme_ops_lock_override_capability` | filter | `( string $capability )`. Who may still save locked items in the Site Editor. Default empty: nobody |
| `block_theme_ops_lock_environments` | filter | `( string[] $environments )`. Environment types where locks are enforced. Default production, or what the Locks tab says |
| `block_theme_ops_lock_message` | filter | `( string $message, string $key )`. The text of a refused save and of the Site Editor notice. Empty falls back to the default |
| `block_theme_ops_lock_link` | filter | `( string $link, string $key )`. The address the message points to. Default the GitHub repository from Settings |
| `block_theme_ops_drift_detected` | action | `( array[] $items, string $context )`. A check found items newly `theme-changed`. `$context` is `upgrade`, `cron` or `cli` |
| `block_theme_ops_checked` | action | `( array[] $items, string $context )`. After every check, with every item |
| `block_theme_ops_snapshot_saved` | action | `( int $post_id, array $snapshot )`. A snapshot of a theme file was stored |
| `block_theme_ops_reset` | action | `( array $item, int $backup_id )`. An item was reset to its theme file |
| `block_theme_ops_reset_undone` | action | `( array $backup, int $post_id )`. A reset was undone |
| `block_theme_ops_merged` | action | `( array $item, int $backup_id, array $plan )`. A theme update was merged into a database copy. `$plan` has `applied`, `conflicts` (with their choices) and `markup` |
| `block_theme_ops_merge_undone` | action | `( array $backup, int $post_id )`. A merge was undone |
| `block_theme_ops_acknowledged` | action | `( array $item )`. Someone chose Keep |
| `block_theme_ops_backups_expired` | action | `( int[] $backup_ids )`. Backups past their undo window were deleted |
| `block_theme_ops_exported` | action | `( array $files, array[] $items, string $context )`. Items were exported |
| `block_theme_ops_pull_request_opened` | action | `( string $url, array[] $items, array $files )`. A pull request was opened |
| `block_theme_ops_before_import` | action | `( array[] $entries, array $plan )`. An import is about to write these items |
| `block_theme_ops_imported` | action | `( array $result, array $plan )`. Items were imported. `$result` has `backup`, `created`, `updated` and `notes` |
| `block_theme_ops_import_undone` | action | `( array $result, array $backup )`. An import was undone. `undone` and `skipped` (key => reason) |
| `block_theme_ops_locks_changed` | action | `( array $new, array $old )`. The locks changed |
| `block_theme_ops_write_blocked` | action | `( string $key, array $postarr )`. A write of a locked item from PHP was refused |
| `block_theme_ops_lock_refuse_write` | filter | `( bool $refuse, string $key, array $postarr )`. Return false to let a write of a locked item from PHP through. Default true |
| `block_theme_ops_save_blocked` | action | `( string $key, WP_REST_Request $request )`. A save of a locked item was refused |
| `block_theme_ops_upgrade_checked` | action | `( array $new )`. The check that follows a theme update of the active theme is done. `$new` is the items it found theme-changed |
| `block_theme_ops_auto_merge` | filter | `( bool $enabled )`. Whether a theme update is merged by itself. Default the setting on the Settings tab, off until turned on |
| `block_theme_ops_auto_merge_limit` | filter | `( int $limit )`. How many items one update merges by itself, the rest wait for you. Default 100, between 1 and 500 |
| `block_theme_ops_auto_merge_records` | filter | `( int $limit )`. How many update records with an Undo are kept. Default 10, between 1 and 100 |
| `block_theme_ops_auto_merged` | action | `( array $record )`. A theme update was merged by itself: `id`, `time`, `theme`, `merged` (key, title, backup) and `left` (key, title, reason) |
| `block_theme_ops_auto_merge_undone` | action | `( array $result, array $record )`. The merges of one update were undone. `undone` and `skipped` (key => reason) |
| `block_theme_ops_capture_request` | filter | `( bool $keep, string $key, string $content )`. Return false to not keep a refused edit as a change request. Default true |
| `block_theme_ops_request_limit` | filter | `( int $limit )`. How many change requests are kept, oldest dropped first. Default 20, between 1 and 100 |
| `block_theme_ops_request_max_size` | filter | `( int $bytes )`. The largest edit kept as a change request. Default 256 KiB, between 1 KiB and 2 MiB |
| `block_theme_ops_request_saved` | action | `( array $request )`. A refused edit was kept: `id`, `key`, `user`, `time` and `content` |
| `block_theme_ops_request_dismissed` | action | `( array $request )`. A change request was dismissed or sent as a pull request |

```php
// Tell the team channel when a deploy leaves Site Editor changes behind.
add_action( 'block_theme_ops_drift_detected', function ( $items, $context ) {
	my_team_alert( sprintf( '%d template(s) ignore the new theme files: %s', count( $items ), implode( ', ', wp_list_pluck( $items, 'key' ) ) ) );
}, 10, 2 );

// Send the email to the developers, not the site owner.
add_filter( 'block_theme_ops_notify_recipients', fn() => array( 'dev@agency.example' ) );

// The repository keeps themes in a monorepo with its own branch naming.
add_filter( 'block_theme_ops_branch_name', fn( $branch ) => 'site-editor/' . gmdate( 'Y-m-d' ) );

// Also export the global styles as a style variation, next to theme.json.
add_filter( 'block_theme_ops_export_files', function ( $files ) {
	if ( isset( $files['theme.json'] ) ) {
		$files['styles/site-editor.json'] = $files['theme.json'];
	}
	return $files;
} );
```

Each item is an array: `id` (post ID), `key` (`templates/<slug>`, `parts/<slug>` or `styles`), `type`, `slug`, `title`, `theme`, `file` (path inside the theme, empty when none), `file_theme` (the child or the parent), `status`, `probable`, `kept`, `modified` and `file_modified` (Unix time), `author` and `author_name` (who last saved it, or `System` when no user was logged in).

JavaScript, through `wp.hooks`, on Appearance > Block Theme Ops:

| Hook | Type | Use |
| --- | --- | --- |
| `blockThemeOps.confirmMessage` | filter | `( string message, { action, items } )`. The question asked in place before a reset, an import or a pull request. `{count}` becomes the number of items. Return `''` to skip it |
| `blockThemeOps.beforeSubmit` | action | `( { action, items } )`. A Block Theme Ops form is about to be sent. `action` is `reset`, `keep`, `unkeep`, `export`, `pr`, `undo`, `reset_identical`, `import_upload`, `import_apply`, `import_discard` or `save_locks`; `items` are post IDs, or item keys for `import_apply` |

```js
wp.hooks.addFilter( 'blockThemeOps.confirmMessage', 'my-plugin', ( message, details ) => ( 'reset' === details.action ? 'Did you export this first?' : message ) );
```

In the Site Editor:

| Hook | Type | Use |
| --- | --- | --- |
| `blockThemeOps.lockMessage` | filter | `( string message, string key )`. The text of the notice shown when a locked item opens |
| `blockThemeOps.driftMessage` | filter | `( string message, object drift )`. The text of the notice shown when the theme changed a template or part you saved. `drift` has `key`, `auto`, `conflicts`, `canMerge`, `diff` and the two links |

## Abilities

On WordPress 6.9 and later, Block Theme Ops registers [abilities](https://developer.wordpress.org/apis/abilities/), which AI agents find and run through the [MCP adapter](https://github.com/WordPress/mcp-adapter) and anything else through the REST API under `/wp-abilities/v1/`. Each one is marked public, which the MCP adapter needs before it lists an ability. The drift, diff, reset and export abilities need the Block Theme Ops capability, and also the edit capability of each post they touch. Import needs the import capability, and locks need the lock capability.

| Ability | Does |
| --- | --- |
| `block-theme-ops/get-drift-report` | Read-only. Every item with its status, and the counts. Input: `status`, `include_kept` |
| `block-theme-ops/get-item-diff` | Read-only. The three versions of one `item` and unified diffs: `reset` (file now to database), `theme_changes` (snapshot to file now) and `customization` (snapshot to database) |
| `block-theme-ops/preview-merge` | Read-only. For one `item` whose theme file changed after it was customized: the changes that merge on their own, the conflicts that need a choice (pass `choices`, conflict ID to `ours` or `theirs`) and the merged markup. Changes nothing |
| `block-theme-ops/preview-theme-update` | Read-only. For the active theme or its parent, when an update is waiting: downloads the package into the temporary folder, reads its templates, parts and theme.json, and says for each Site Editor change you may edit whether the update merges cleanly, needs choices or cannot merge. Installs nothing |
| `block-theme-ops/merge-theme-update` | Destructive. Saves that merge after a backup. Every conflict needs a choice in `choices`. Returns the backup ID and when the undo window ends |
| `block-theme-ops/export-changes` | Read-only. The theme files for `items`, by path. Default: every item that is not identical |
| `block-theme-ops/reset-to-theme` | Destructive. Resets one `item`, or every identical one with `identical: true`, keeping backups. Returns the backup IDs and when the undo window ends |
| `block-theme-ops/preview-import` | Read-only. Reads a `zip` (base64) and says what an import would change: each item is new, changed, identical or for another theme, with the navigation menus and media this site lacks. Changes nothing |
| `block-theme-ops/apply-import` | Destructive. Imports the `zip` (base64), the keys in `items` or, with none, every new item and every changed item this site has not customized (`all` adds the customized ones), with `confirm_theme` for a child or parent theme. Returns the backup ID and when the undo window ends |
| `block-theme-ops/undo-change` | Destructive. Undoes a reset, a merge or an import from its `backup_id` |
| `block-theme-ops/get-locks` | Read-only. What is locked, where it is enforced, and whether it is enforced on this site |
| `block-theme-ops/set-locks` | Changes the locks, nothing else (idempotent, not destructive). Input: `lock`, `unlock`, `all`, `environments`. Needs the lock capability |

An `item` is a post ID, `templates/<slug>`, `parts/<slug>`, `styles` or a bare slug.

## WP-CLI

```sh
wp block-theme-ops status [--status=<status>] [--kept] [--format=table|csv|json|yaml|ids|count]
wp block-theme-ops diff <item> [--against=file|theme|snapshot]
wp block-theme-ops reset <item>... [--yes]
wp block-theme-ops reset --identical [--yes]
wp block-theme-ops merge <item> [--dry-run] [--ours=<ids>] [--theirs=<ids>] [--all-ours] [--all-theirs] [--yes]
wp block-theme-ops preview-update [<theme>] [--format=table|csv|json|yaml|count]
wp block-theme-ops undo <backup>
wp block-theme-ops import <zip> [--dry-run] [--only=<items>] [--all] [--confirm-theme] [--yes] [--format=table|csv|json|yaml|count]
wp block-theme-ops locks [--format=table|csv|json|yaml|count]
wp block-theme-ops lock [<item>...] [--all] [--environments=<types>]
wp block-theme-ops unlock [<item>...] [--all]
wp block-theme-ops auto-merges [--format=table|csv|json|yaml|count]
wp block-theme-ops undo-auto-merge <id>
wp block-theme-ops requests [--format=table|csv|json|yaml|count]
wp block-theme-ops request-pr <id>
wp block-theme-ops request-dismiss <id>
wp block-theme-ops backups [--format=table|csv|json|yaml|ids|count]
wp block-theme-ops keep <item>... [--undo]
wp block-theme-ops export [<item>...] [--zip=<file>] [--pr] [--format=table|json]
wp block-theme-ops check
```

`check` runs the drift check now and exits with 1 when any item is `theme-changed` and not kept, so a deploy script can stop:

```sh
wp block-theme-ops check || echo "Site Editor changes hide the new theme files"
```

## PHP API

```php
$plugin = AryanX\Axle\BlockThemeOps\Plugin::instance();

$plugin->drift()->items( array( 'status' => 'theme-changed', 'kept' => false ) );
$item = $plugin->drift()->get( 'parts/header' );
$plugin->operations()->reset( $item );           // array( 'item' => ..., 'backup' => 123 ) or WP_Error
$plugin->operations()->undo( 123 );
$plan = $plugin->merger()->plan( $item );           // markup, applied changes, conflicts; nothing written
$plugin->merger()->apply( $item, array( 'c0.1' => 'theirs' ) );  // backs up, then merges; array or WP_Error
$plugin->exporter()->files( array( $item ), 'cli' );
$payload = $plugin->importer()->read_zip( '/path/to/staging.zip' );   // array or WP_Error
$plugin->importer()->plan( $payload );                                // what would change
$plugin->importer()->apply( $payload, array( 'parts/header' ) );      // array( 'backup' => 9, ... ) or WP_Error
$plugin->locks()->set_items( array( 'parts/header' ), true );
$plugin->checker()->run( 'cli' );                // items newly theme-changed
```

## Data

| Where | Contents |
| --- | --- |
| `block_theme_ops_settings` option | Email on or off, repository, base branch, theme folder and the saved token, encrypted with a key made from the site's salts. The token is never returned by the REST API or abilities, and the constant wins over it |
| `block_theme_ops_locks` option | Locked item keys, "everything from the theme" and the environments where locks are enforced |
| `block_theme_ops_import_<user>_<token>` transient | An uploaded zip waiting for review, for an hour |
| `block_theme_ops_alerts` option | Post IDs of items waiting for review, and what found them |
| `_block_theme_ops_snapshot` post meta | The theme file at the time of the edit: contents, hash, path and time |
| `_block_theme_ops_editor` post meta | User ID of whoever last saved the item in the Site Editor |
| `_block_theme_ops_kept`, `_block_theme_ops_notified` post meta | Hash of the theme file when it was kept, and when it was last reported |
| `bto_backup` posts | Reset items, merged items and imports, with the user IDs of who last edited and who reset or imported them, until the undo window ends |
| `block_theme_ops_check` cron event | The scheduled check |

Uninstalling removes all of it on every site of a network. The Site Editor changes themselves stay.

## Privacy

The editor and backup user IDs take part in **Tools > Export Personal Data** and **Tools > Erase Personal Data**, and **Settings > Privacy** gets suggested policy text. Opening a pull request sends the exported files and the editors' display names to GitHub, only when an administrator asks for it.

## Multisite

Everything works per site: each site has its own items, settings, token and alerts.
