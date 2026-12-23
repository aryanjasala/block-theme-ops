=== Block Theme Ops ===
Contributors: aryanjasala
Tags: site editor, block theme, templates, theme.json, github
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Merge a theme update into your Site Editor changes, or reset them, send them to Git, move them to another site or lock them.

== Description ==

When someone edits a template, a template part or the global styles in the Site Editor, WordPress saves a copy in the database. From then on the site uses that copy and ignores the theme file. Deploy a new version of the theme and nothing tells you the site still shows the old one.

Block Theme Ops lists every one of those database copies for the active theme and tells you how each one relates to its theme file:

* **Theme changed**: the theme file changed after the edit. The site ignores the newer file. This is the one to look at.
* **Customized**: changed in the Site Editor, and the theme file has not changed since.
* **Database only**: made in the Site Editor, with no theme file behind it.
* **Identical**: the database copy matches the theme file, so it is safe to reset.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

= See what changed =

Appearance > Block Theme Ops shows the counts per status and a list of every item, with its theme file, when it was saved in the Site Editor and by whom. Open an item for three diffs:

* the database copy against the theme file now, which is what a reset throws away
* the theme file at the time of the edit against the theme file now, which is what the site is ignoring
* the theme file at the time of the edit against the database copy, which is the customization itself

To tell those apart, Block Theme Ops keeps a snapshot of the theme file every time a template, part or global styles are saved. For global styles it only reports a theme change when the theme changed a value the user changed too.

= Merge a theme update into your changes =

The theme update fixed the header and added a cart icon. Your header has a change from the Site Editor, so the site shows neither. Until now the choice was Reset (lose your change) or Keep (miss the theme's).

**Merge theme changes** combines both, block by block, using the copy of the theme file taken when you saved your version:

* A change only the theme made, such as the cart icon, is added.
* A change only you made is kept.
* A block both of you changed is a conflict. You see the two versions side by side and choose one.
* You see the result rendered, and the markup before and after, before anything is saved.
* One backup is made, and Undo puts your earlier copy back for 30 days.

Open a template or part in the Site Editor whose theme file changed since you saved it, and a notice says so, with **See what the theme changed**, **Merge** and **Reset**.

= Preview a theme update before you apply it =

A theme update is waiting on the Updates screen and you wonder which of your Site Editor changes it will hide.

* The Theme update tab reads the template files in the update package, without installing it, and compares them with your changes the way Merge does.
* For each of your changes it says whether the update would be hidden, whether a merge runs clean or needs a choice, or whether it cannot merge at all.
* Nothing is installed or changed. The package is downloaded into the temporary folder and deleted again.
* `wp block-theme-ops preview-update` gives the same answer for scripts.

= Fix it =

* **Reset to theme file** deletes the database copy so the theme file takes over. A backup is kept for 30 days and Undo, in the list under the items, puts it back as it was.
* **Keep** says the database copy is on purpose. It drops out of the list and the alerts until its theme file changes again.
* **Reset all identical** cleans up copies that match their files in one go.

= Get the changes into Git =

* **Download a zip** laid out like the theme: `templates/*.html`, `parts/*.html` and a `theme.json` with the style changes merged in.
* **Open a GitHub pull request** with the changes as one commit on a new branch. The description lists each item, who last edited it and when. Set the repository, base branch and the theme's folder in the repository, and give it a fine-grained token, preferably through the `BLOCK_THEME_OPS_GITHUB_TOKEN` constant in wp-config.php.

= Move changes from staging to production =

Someone approved the new header on staging. Do not rebuild it by hand on the live site.

* On staging, Download zip. On the live site, open the Import tab and upload it. Nothing changes yet.
* The preview says, for each template, template part and the global styles, whether it is new, changed, identical or for another theme. If the live site has its own change to the same item, it is flagged, left unticked and shown as a second diff.
* Navigation menus are matched by slug, the staging address is rewritten to the live one, and media that is not in the live Media Library is listed instead of pointing at the wrong file.
* Choose the items and import. Everything it overwrites is backed up, and one Undo puts it all back for 30 days. An item Undo has to leave alone stays in the backup, so you can try again.

The zip is only read as text. Files with PHP tags, paths that leave the theme folder, symbolic links, anything that is not a template, a template part or theme.json, oversized files and zip bombs are skipped and listed. Nothing in the zip is run.

= Merge a theme update by itself =

Off until you turn it on under Settings. Right after WordPress updates the theme, the templates and parts you changed get the theme's new blocks and keep yours, when the merge has no conflict. Items where both changed the same block are left for you. Each merge keeps a backup, and one Undo on the main screen puts every merged item back. It does not undo the theme update itself: the new theme files stay, and the screen says so next to the button.

= Lock templates that belong to Git =

The header is deployed from the theme repository, and someone keeps "fixing" it in the Site Editor. The next deploy is then ignored.

Lock the header, and the navigation menu it uses is locked with it. On a copy that Staging Guard marks as staging, locks are off even when WordPress still says production there.

* Lock single templates, template parts or the global styles, or everything that comes from the theme, on the Locks tab.
* A save from the Site Editor, the REST API or PHP (another plugin, `wp post update`) is refused with a message that says where to change it, and the Site Editor shows a notice when someone opens a locked item, so nobody types for ten minutes first.
* A refused edit of a template or a template part is kept as a change request, and the message says so. Nothing is applied to the site. On the Locks tab a developer reads the difference, then opens a GitHub pull request with it or dismisses it.
* Locks apply on production by default, and on the environments you tick. Nobody can override a lock unless a developer allows a capability. Turn the lock off on the Locks tab.
* Reset, import and Undo here still work.

= Know when a deploy left changes behind =

Right after WordPress updates the active theme, and once a day for deploys through Git, SFTP or rsync, Block Theme Ops compares the theme files. Items that went "theme changed" show in a notice on the Dashboard, Themes, Site Editor and Updates screens, in Site Health, and in an email if you turn that on.

= From the command line =

`wp block-theme-ops status [--status=<status>] [--format=<format>]`
`wp block-theme-ops diff <item> [--against=file|theme|snapshot]`
`wp block-theme-ops reset <item>... [--yes]`
`wp block-theme-ops reset --identical [--yes]`
`wp block-theme-ops undo <backup>`
`wp block-theme-ops keep <item>... [--undo]`
`wp block-theme-ops export [<item>...] [--zip=<file>] [--pr]`
`wp block-theme-ops import <zip> [--dry-run] [--only=<items>] [--all] [--yes]`
`wp block-theme-ops lock [<item>...] [--all] [--environments=<types>]`
`wp block-theme-ops unlock [<item>...] [--all]`
`wp block-theme-ops locks`
`wp block-theme-ops auto-merges`
`wp block-theme-ops undo-auto-merge <id>`
`wp block-theme-ops requests`
`wp block-theme-ops request-pr <id>`
`wp block-theme-ops request-dismiss <id>`
`wp block-theme-ops check`

`check` exits with 1 when any item is "theme changed", so a deploy script or CI job can stop and tell you.

= For AI agents =

On WordPress 6.9 and later the plugin registers read-only abilities for the drift report, the diff of one item, the merge preview, the preview of a waiting theme update, the export, the import preview and the locks, so agents can use them through the MCP adapter. None of them changes the site. Each one also checks the capability of the post it touches.

== External services ==

When an administrator clicks "Preview what it would hide" on the Theme update tab, or runs `wp block-theme-ops preview-update`, Block Theme Ops downloads the update package for the active theme or its parent from the address WordPress already holds for that update (for a theme from wordpress.org, downloads.wordpress.org; for another theme, its own update server). Only the request for the package is sent, with no data about your site. The package is saved in the temporary folder, read and deleted. Nothing is requested on a schedule.

WordPress.org's privacy policy: https://wordpress.org/about/privacy/

Block Theme Ops connects to the GitHub REST API (https://api.github.com) only when an administrator clicks "Open pull request" on Appearance > Block Theme Ops, or runs `wp block-theme-ops export --pr`. Nothing is sent otherwise, and nothing is sent on a schedule.

When it does, it sends the exported template, template part and theme.json files, the display names of the people who last edited them and when, the site's name and address, and the access token you set. It reads the base branch, creates a commit and a branch, and opens a pull request in the repository you set.

GitHub's terms of service: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service
GitHub's privacy statement: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

== Frequently Asked Questions ==

= Does it change anything on its own? =

No. Nothing changes on the site until you reset, keep or export something. Saves in the Site Editor and the checks only record snapshots of theme files, show the notice and, when you turn it on, send the email.

= Why "probably" on some items? =

Customizations saved before Block Theme Ops was active have no snapshot of the theme file from that time. For those it compares dates: a theme file newer than the database copy probably changed after the edit. The first check after activation takes a snapshot of each file, so later theme changes are certain.

= I edited the template again in the Site Editor. Why does it still say "theme changed"? =

Saving again does not bring in the theme's changes. The site still ignores the newer file. Reset it, or choose Keep if the database copy is what you want.

= Does it work with child themes? =

Yes. Templates and parts are looked up in the child theme first and then in the parent, the same way WordPress does. For global styles it compares the child theme's theme.json, or the parent's when the child has none.

= Where should the GitHub token come from? =

Best: `define( 'BLOCK_THEME_OPS_GITHUB_TOKEN', '...' );` in wp-config.php, or an environment variable with the same name. A token saved on the settings screen works too. It is stored encrypted in the database and never shown again after you save it. Use a fine-grained token for one repository with read and write access to Contents and Pull requests.

= Does import overwrite what is on the live site? =

Only what you choose, and only after the preview. Items the live site changed too are not ticked for you, and WP-CLI leaves them alone unless you pass `--all` or name them with `--only`. Every item it overwrites is backed up first, and Undo restores them all for 30 days.

= What happens to an edit that a lock refused? =

For a template or a template part, the edit is kept as a change request: it is not applied. A developer sees it on the Locks tab with a diff and can send it as a pull request or dismiss it. Edits of the global styles and navigation menus are refused and not kept.

= Can a locked template still be changed? =

Not in the Site Editor, through the REST API or from PHP on the environments where locks apply. Change the theme file and deploy it, or turn the lock off on the Locks tab. A lock does not remove a copy that was saved earlier: reset it from the main screen.

= What does Merge do when it cannot tell who changed what? =

It stops and says why. Merge needs the copy of the theme file taken when the item was saved. An item saved before Block Theme Ops was active has no such copy, so only Reset and Keep are offered. Global styles are values, not blocks, so they are not merged either.

= Can it open merge requests on GitLab? =

Not yet. The Git host sits behind an interface, and another one can be plugged in with the `block_theme_ops_git_provider` filter.

== Screenshots ==

1. Appearance > Block Theme Ops: counts per status and every Site Editor change of the active theme.
2. One template part: the database copy against the theme file now, and what the theme changed since the edit.
3. A pull request opened on GitHub with the selected Site Editor changes.
4. The notice after a theme update leaves a Site Editor change behind.
5. The Import tab: what a zip from another site would change, item by item.
6. The Locks tab: which templates cannot be saved from the Site Editor.
7. Merging a theme update: what merges on its own, a choice for the one conflict, and the result.
8. The Site Editor says the theme changed a template, with the diff, Merge and Reset.
9. Undo for a merge and a reset, in the list under the items.

== Changelog ==

= 1.2.1 =
* Fix: keep skipped items so an undo can be run again
* Fix: say what undoing a theme update merge leaves in place
* Fix: print item keys for --format=ids where rows have no ID
* Fix: reject an unknown environment name for template locks
* Fix: keep the snapshot when a global styles reset fails
* Fix: exit with an error when an undo leaves items behind
* Fix: keep WP-CLI messages out of machine readable output
* Fix: keep embeds when templates are written with no user signed in
* Fix: let WP-CLI undo a merge when no user is signed in

= 1.2.0 =
* New: show waiting change requests in Site Health
* Fix: send the export zip without an escaping exception
* Fix: register read-only abilities only
* New: merge a theme update by itself, with one Undo
* New: keep an edit a lock refused as a change request
* New: preview a theme update before you apply it
* Fix: check other network sites after a network theme update
* Fix: locks also refuse writes from PHP
* Fix: import with no item list skips items changed on this site
* Fix: keep Undo and the count when a bulk reset fails part way
* Fix: check each post when undoing a reset or import

= 1.1.0 =
* New: wrap long code values on small screens

= 1.0.0 =
* First release.
