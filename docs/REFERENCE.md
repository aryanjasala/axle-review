# Reference

## Review links

A link is a URL like `https://example.com/?axle_review=<token>`. The token is 32 random bytes in base64url. Only its HMAC (SHA-256, keyed with `wp_salt( 'auth' )`) is stored, so the URL is shown once, when the link is made, and never again.

Each link has:

- an expiry, from one hour to 30 days (default 7 days, from Settings > Writing > Review)
- a view limit: 0 is unlimited, 1 opens once. A view is a new session, counted atomically, so two people opening a view-once link at the same moment cannot both get in. A session lasts 12 hours or until the link expires, so the reviewer can come back to it
- an optional email lock ("Only this person can open it"): the page shows the address with its middle hidden (`p•••@acme.com`) and one button. After the reviewer asks for a code (6 digits, valid 10 minutes), step 2 shows the code field and **Send a new code**. The last two codes work, so a second click does not make the first email useless. A forwarded link still asks for the code. In the editor and on the Review links view, the one email field also sends the link to that address
- an optional password, stored with `wp_hash_password()`
- whether the reviewer may leave notes, and whether they see notes other reviewers left

Five wrong codes or passwords lock the visitor's IP address out for 15 minutes. A wrong try never lengthens a code's life, and five wrong tries drop the codes, so the reviewer asks for a new one. The link as a whole only locks after ten times that many failures from all visitors together (`axle_review_link_fail_ceiling`), so a forwarded link cannot lock the real reviewer out. When one visitor reaches the limit, the person who made the link gets an email (at most one an hour) with the address of the Review links view, where they can Revoke the link or Ask again. At most five codes are sent per link in 15 minutes.

A link stops working when it expires, reaches its view limit (open sessions keep working), is revoked, when its post is published, made private or trashed (`axle_review_kill_link_on_status`), when the post is deleted (its links and their activity are deleted too), or when the user who made it is deleted. **Pause all links** on the Review links view of Dashboard > Notes turns every link off until it is resumed; on multisite a network admin can pause every site from Network Admin > Settings > Review Links.

The code, password and refused-link pages are WordPress's own login screen (the `login` stylesheet, `body.login`, the site icon and name, core buttons), built with the shared `guest_page()`. A link that does not open shows the reason (expired, used, revoked, paused) in the red notice and HTTP status 404. An unknown token gets the same page with a generic message. The forms are protected by a signed token tied to the link (the CSRF protection for logged-out visitors, who have no nonce).

The gate sets two cookies: `axr_<link id>` (the session, HttpOnly, SameSite=Lax, up to 12 hours) and `axr_step_<link id>` (15 minutes, between the code and the password). Both are named in the suggested privacy text.

## The review page

The theme renders the draft like a published post. The main query asks for the post with its own status, which `WP_Query` lets through, so nothing pretends the post is published. Every review response sends:

- `Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0` and core's no-cache headers
- `X-Robots-Tag: noindex, nofollow`, and a `noindex, nofollow` robots meta tag
- `Referrer-Policy: no-referrer`
- the `DONOTCACHEPAGE` constant, which page caching plugins respect

Comments are closed on the review page. A post with a post password still asks for it.

The page shows the draft and nothing else about the site. There is no admin bar, even for a signed-in visitor. Every query other than the main one (widgets, query loops, shortcodes) only sees public posts and attachments, so a block that lists posts cannot list other drafts. The head carries no shortlink, canonical link, REST or oEmbed discovery link, which would give away the draft's address.

The toolbar has **Leave a note**, **View notes I left**, **Approve** and **Request changes** (see Sign-off below). In note mode every block of the post is outlined: click one, or Tab to it and press Enter, to open the note popover. Escape closes the popover, then leaves note mode. Text selected in the block travels with the note as a quote. The reviewer's name is kept for the browser session.

The review render marks each block of the post with `data-axr-block` (its path), `data-axr-hash` (a fingerprint of its name and text) and `data-axr-name` (the block name), using `WP_HTML_Tag_Processor` on the block's first tag.

## Sign-off

A reviewer can answer with **Approve** or **Request changes**. Requesting changes needs a comment. Their name is asked once and stored with the link. One answer per link, and they can change it until the link ends. A read-only link (notes turned off) cannot answer (`axle_review_link_can_decide`), and one link takes at most 20 answers an hour.

Each answer is stored on the link row: the decision, name, comment, when, and a **fingerprint** of the post. The fingerprint is a hash of the title, excerpt, featured image and one hash per block (name, attributes and its own HTML). It holds no text. A Note attached to a block is not an edit: `metadata.noteId` is left out of the hash. Moving a block is not a change either.

The page sends the fingerprint of what the reviewer was looking at. If the draft changed while they read it, the answer is refused with a message to reload, so nobody approves text they have not seen.

The answer is mirrored as a Note on the post, so it shows in Dashboard > Notes (and in the "From reviewers" view): an approval is a resolved note, a request for changes is an open note, so it also counts for the publish gate. Editors get the same instant email, digest and Slack message as for any reviewer note. The note is not on a block, and reviewers never see it in their own list.

### When the post is edited later

Every save of the post, and every change of the featured image or of a covered custom field or term, compares the post with each approval. An approval covers the title, excerpt, featured image and blocks, and also the **slug**, the **scheduled date**, the **terms** of every public taxonomy and the custom fields that decide what visitors and search engines get: the page template, the SEO title, description, canonical URL and robots setting of Yoast SEO and Rank Math, and every field registered with `show_in_rest`. A site adds fields with `axle_review_fingerprint_fields` and taxonomies with `axle_review_fingerprint_taxonomies`. The list shows these as "Slug", "Publish date", "Categories", "SEO description" and so on, never the value. Going live on schedule is not an edit. Approvals given before this was tracked still match on what they recorded. An approval that no longer matches is marked outdated once (`axle_review_approval_outdated`) and shows **Edited since approval** with the list of changed blocks, in the editor panel, on Tools > Review Links and on the posts list ("1 of 3 approved, 1 edited since approval"). Put the post back and the approval is fresh again.

**Ask again** (editor panel, Tools > Review Links, `wp axle-review link ask-again <id>`) gives the link a new token, because only a hash of the URL is kept. The new URL is shown once and emailed to the link's address when it has one. The old URL stops working. When someone who can publish past the gate made a link with a label and no email address, only someone with the same right can ask again, because the new URL would let them answer for that team. A link that has less than three days left is extended to three days (`axle_review_reask_days`). The reviewer then sees only what changed since their answer.

### The publish gate and approvals

**Teams that must each approve** (Settings > Writing > Review > Publish gate, one per line, up to 10) makes the gate wait for one approval from every team, whatever the count above. A link belongs to a team when its label is the team's name, ignoring case and spaces at the ends, so give the Legal link the label `Legal`. A team's approval is as strong as the gate, so only someone who can publish past the gate (editors and administrators by default) can make a link with a team's name as its label. A post type can have its own list under the same setting, and one post can have its own, set on the Review links screen of that post or with `wp axle-review review teams <post> <team>...` (working copies follow their live page); the post's list wins over the type's, and the type's over the site's. When a link's review-by date comes up, undated links of teams that have not approved are reminded too. Any one fresh approval from a link of a team covers it; two approvals from one team never cover another. Towards the count above, one person holding several links counts once: links with the same email address are one person, and a link without an address is matched on the name typed. An approval of an older version covers nothing when older approvals do not count. The gate message and the pre-publish panel name the teams still missing. Revoked links, and links given a new address with Ask again, keep their label and so their team.

Settings > Writing > Review > Publish gate has **Approvals needed** (0 asks for none) and **Approvals of an older version of the post do not count** (on by default). The gate looks at the post as it will be after the save, so an approval does not cover an edit made in the same click that publishes. A revoked link's approval never counts. Too few approvals returns the error `axle_review_approvals_missing`, HTTP 409. Users with the override capability can publish anyway with a reason, which is logged as a resolved note on the post. Nothing changes while the gate is off.

## What changed since your last visit

Each link keeps two snapshots of the post: the one from the reviewer's last finished visit, which is the baseline for this visit, and the one from the latest page load. A new session promotes the latest load to baseline, so reloading the page keeps the highlights and the next visit starts fresh. After **Ask again**, the baseline is the reviewer's answer.

On a return visit a bar says "5 changes since your visit on Monday", with **Next change** and **Previous change** (focus moves to the block, and the position is announced), **Close**, and the removed blocks and changed title, excerpt or featured image listed. Changed blocks are outlined and marked "Changed", new blocks "New". Each changed block has **Show previous text**.

The old text comes from the newest core revision with the same content as the snapshot. With revisions off for the post type (or `wp_revisions_to_keep` at 0), or when a revision was pruned, the bar still marks the changed blocks and says the earlier text is not available. The editor panel tells editors when revisions are off.

## Reviewer notes become core Notes

A note from the toolbar goes to `POST /wp-json/axle-review/v1/guest/notes`. It needs the link's signed session cookie (`axr_<link id>`, HttpOnly, SameSite=Lax) and a nonce bound to that session, has a honeypot field, a minimum time on the page (3 seconds) and a limit of 30 notes and replies per link per hour. It never sets a current user.

The note is saved with `wp_insert_comment()` as a core Note: `comment_type` `note`, `comment_approved` 0 (open), `user_id` 0, the reviewer's name, and their email (the link's address when the link is email-locked). The text is plain text, stripped of tags and capped at 2,000 characters. Then its ID goes into the block's `metadata.noteId` in `post_content`:

1. the block at the path, when its fingerprint matches
2. else any block with that fingerprint (the block moved)
3. else the first top-level block that can take a note, and the note starts with the quoted text (the block was deleted). `axle_review_guest_note_orphaned` fires

On WordPress 7.1 and later `noteId` is an array, as core writes it; on 6.9 and 7.0 it is a single number, so a block holds one note thread and a block that has one is skipped. The content is written with `wp_update_post()` under a 10-second lock, without a revision, and without kses (the request has no user, and kses would strip what editors may use, such as embeds).

**An editor with the post open.** Their next save would overwrite `post_content` and drop the new ID. So each reviewer note keeps the comment meta `_axr_pending_attach`. On every save of the post (`wp_insert_post_data`), any pending note missing from the saved content goes back on its block. The open editor also asks `GET /axle-review/v1/notes/pending` every 20 seconds and puts new notes on their blocks with `updateBlockAttributes`, so the editor shows them and its next save has them. A save that already has the note clears the flag. Flags older than a day are dropped. `wp axle-review notes reattach <post>` retries by hand.

Editors reply, resolve and reopen reviewer notes in the Notes sidebar like any note. The reviewer sees replies to their own threads (same session, or the same verified email on another link) on their next visit, and can reply in them. They do not see other reviewers' threads unless the link allows it, and never editors' own notes.

## Review a change to a live page

A published post has no review links: they stop when it is published. To review a change to a live page, choose **Ask for review of a change** in the editor's Share for review panel (or `wp axle-review change request <post>`). That makes a **working copy**: a draft of the same post type with the live post's title, content, excerpt and meta, and no Notes. It points to the live post (post meta `_axr_change_of` on the copy, `_axr_change_copy` on the live post). A live post has one open copy.

Review links, Notes, approvals and the publish gate work on the copy as on any draft. A reviewer who opens a link to the copy sees a bar such as "3 changes from the live page", with the same Next change and Show previous text as for a return visit. The baseline is the live post (after **Ask again**, it is the reviewer's answer). The posts list marks both posts "Change in review".

A copy cannot be published directly: a save that sets `publish` or `future` stays a draft, and REST returns `axle_review_change_use_merge`, HTTP 409. **Publish the change** (editor panel, `POST /changes/publish`, `wp axle-review change publish <copy>`, the `publish-change` ability) does this, after the gate, when the copy has its approvals and no open notes:

1. A core revision of the live post is saved, and its title, content, excerpt and meta are stored as the Undo record.
2. The live post gets the copy's title, content and excerpt. It keeps its ID, URL, slug, date, author, status, comments and terms. Notes that were on unchanged blocks of the live post stay on those blocks.
3. Post meta moves from the copy to the live post, key by key: keys the copy lacks are removed, so the live post ends up like the copy. A key only the live page changed meanwhile (a new SEO description, an updated field) is left as it is on the live page. The featured image is meta, so it moves too. Keys such as `_edit_lock`, `_wp_old_slug`, `_oembed_*` and `_axr_*` stay out (`axle_review_change_skip_meta`).
4. The copy's Notes (threads, replies, resolved ones) move to the live post.
5. A resolved note on the live post records who published the change and how many reviewers approved it (not their names).
6. The copy and its review links are deleted.

### Edits made to the live page meanwhile

When a copy is made, the live post's title, excerpt and content are kept in `_axr_change_base_content`. Publishing then merges three versions: that starting text, the live page now, and the copy. Top-level blocks are matched by a hash of the block and everything inside it, so a block that only moved is not a change.

- A block only the live page changed stays as the live page has it. A block only the copy changed takes the copy's version. A title or excerpt is handled the same way.
- A part both sides changed, to different results, is a **conflict**. Publishing asks with `axle_review_live_changed` (HTTP 409, with the conflicts and how many live edits are kept), and the editor shows each conflict with the live text and the copy's text and a choice for each. Send the choices as `resolve` (`{"block:0": "live", "title": "copy"}`) to `POST /changes/publish`, or `--keep-live=block:0,title` to `wp axle-review change publish`.
- `GET /changes/plan?post=<copy>` and `wp axle-review change plan <copy>` show what would be kept and what clashes, without changing anything.
- `overwrite` still replaces every live edit with the copy. They stay in the Undo.
- A copy made before this version has no starting text, so it keeps the old rule: publishing asks, and `overwrite` replaces the live edits. A site that wants that rule everywhere returns false from `axle_review_change_merge_live_edits`.
- A block is merged as a whole: two edits inside the same Group or Columns block are a conflict, even in different paragraphs.

Only one merge runs at a time for a post.

**Undo that change** (editor panel on the live post, `POST /changes/undo`, `wp axle-review change undo <post>`, the `undo-change` ability) puts back the title, content, excerpt and meta from before the merge. Notes stay where they are. If the post was edited since the merge, Undo asks first (`axle_review_undo_edited`). **Discard this copy** deletes the copy without touching the live post.

Who may do what is checked on the post each action touches: asking for review needs the share capability on the live post and the post type's `create_posts`; publishing needs `edit_post` on the copy and the live post and the type's `publish_posts`; discarding needs `delete_post` on the copy; undoing needs `edit_post` on the live post and `publish_posts`. A person who cannot edit a post is not told its title. Terms stay with the live post unless `axle_review_change_merge_terms` returns true.

## What went live next to what was approved

Links end when a post goes live and events are pruned after 90 days, so "did legal approve this sentence?" has no answer months later. Axle Review keeps two small text snapshots to answer it. Each time a reviewer approves, the text of the post at that moment is saved on the decision's note (`_axr_approved_text`). When the post goes live, by publishing, scheduling or **Publish the change**, its text is saved on the post (`_axr_went_live`). A snapshot holds block names, a hash and the text of each block cut to 400 characters (`axle_review_snapshot_text_limit`, at most 400 blocks, `axle_review_snapshot_max_blocks`). It works when revisions are off or pruned.

A published post's editor panel has **Compare what went live with what was approved**. It lists every approval, and for each the blocks that changed after approval, went live without approval, or were approved and are not live. `GET /went-live?post=<id>` (needs `edit_post`) and `wp axle-review review went-live <post>` give the same report. For a post that was live before the snapshots existed, there is no live text: the report compares with the post as it is now and says so. Erasing a reviewer's note removes its snapshot.

## Launches

A **launch** is a named set of drafts that go out together. **Dashboard > Notes > Review links > Launches** (or `wp axle-review launch create <name> <post> <post>...`) makes one: every post gets its own ordinary review link, and one **launch address** (`?axle_review_launch=<token>`) opens a page that lists every draft with where it stands (approved, edited since approval, changes requested, waiting) and an **Open** button to each. Notes, approvals, the "what changed since your visit" bar and the gate work on each post as on any other.

The launch address is the only secret. Each post's own token is derived from it with an HMAC, so nothing is stored in the clear, and only the hash of the launch address is kept. Like a plain review link, the launch address has no password or email code of its own: share it with people you would share the drafts with.

The launch counts as approved only when every post in it is approved and not edited since. While it is not, the publish gate holds back each of its posts with `axle_review_launch_waiting` (HTTP 409), even a post that has its own approvals (`axle_review_launch_holds` turns that off). The gate must be on for the posts, as for any gate rule. Revoking a member's link takes its approval back, unless the post is already live. The launch page shows no title for a draft whose link no longer works, or for a post made private or trashed. A post that goes live keeps its place in the launch and shows as "Already live"; the rest stay open. Revoking a launch revokes the link of each post. A launch holds 2 to 50 posts (`axle_review_launch_max_posts`), and the person who makes it needs the share capability on every post.

## Publish when approved

Someone who can publish a draft sets a time, and the post goes live then by itself, but only if it is approved. In the editor it is the **Publish when approved** panel before publishing; from WP-CLI it is `wp axle-review publish arm <post> --at="2027-01-05 09:00"` (the time is in the site's time zone). The post must be a draft or pending, the publish gate must be on for its post type, and the time must be at least a minute ahead and within 30 days (`axle_review_publish_when_horizon`).

When the time comes the plugin runs the same checks a manual publish faces, as the person who armed it: that person must still be able to publish the post (`axle_review_publish_when_capability`, a meta capability checked against the post), the publish gate must pass (open notes, approvals, teams, launch), and at least one fresh approval must count. If any check fails, the post stays a draft, the arming is removed, nothing is retried, and the person gets an email with the reason. Publishing or trashing the post by hand, or deleting it, takes the arming off. Editing the post after approval makes the approval stale, so the check fails and the person is told.

Armed posts keep two post meta keys, `_axr_publish_at` and `_axr_publish_by`, and one WP-Cron single event each. Both go on uninstall.

## Dashboard > Notes

One menu item holds notes and review links. The views are core-style links above the list, with counts. Needs `edit_posts` (`axle_review_inbox_capability`). Each row is checked with `edit_post` on its post; users without `edit_others_posts` see notes on their own posts.

| View | Lists |
| --- | --- |
| Unresolved | Open top-level notes (the default) |
| Mentions me | Notes and replies that mention you (WordPress 7.1+): a `LIKE` on `user-<id>`, then `wp_get_note_mentioned_user_ids()` |
| On my posts | Notes on posts you wrote |
| From reviewers | Notes left through review links |
| Resolved | Resolved top-level notes |
| All | Open and resolved |
| Review links | The links you may manage, with their status, views, notes and answer. Create a link for a post, Revoke (one or in bulk), Ask again, see activity, Pause all links. Tools > Review Links redirects here |

Filters (next to Bulk actions, as on Comments): post type, note author and date, and a post (from the Notes column). The Review links view filters by status and creator. Each row: the note, its author (users by name, reviewers as "Guest: name"), the post with a link that opens the editor on that note, the block type, age, replies and status. Row actions: Open in editor, Resolve, Reopen, and an inline reply. Bulk Resolve and Reopen.

Resolve and reopen write what the editor writes: the note's status (`hold` or `approve`) and an empty child note with `_wp_note_status` (`resolved` or `reopen`). Counts are cached in the object cache (group `axle_review`) until a note changes.

## Publish gate

Off by default; Settings > Writing > Review. When on, a post with open top-level notes cannot move to `publish` or `future`:

- block editor and REST: `rest_pre_insert_{post_type}` returns the error `axle_review_unresolved_notes`, HTTP 409, with the note IDs in `data.notes`
- classic editor and code: `wp_insert_post_data` keeps the old status and the user sees a notice
- a new post sent as published in its first save, when approvals are needed: REST returns `axle_review_approvals_missing`, HTTP 409, and a post from an XML-RPC app is saved as a draft. Posts created by code (importers, WP-CLI, cron, other plugins) are not held back; `axle_review_gate_new_posts` changes that

Options: which post types (default: all with Notes support), whether reviewer notes count, whether notes whose block was deleted count. The editor's pre-publish panel lists the open notes with a **Show** button. Users with `edit_others_posts` (`axle_review_gate_override_capability`) can publish anyway after giving a reason; the reason is added as a reply to each open note and the override lasts 10 minutes. Scheduled posts are checked when they are scheduled, not when cron publishes them.

## Alerts

Each user picks on their profile: **Right away** (default), **Hourly digest**, **Daily digest** (8:00 site time) or **Off**.

- **Reviewer notes on my posts**: the post author by default (`axle_review_notify_recipients`)
- **Replies to notes I started**: the user who started the thread
- **Mentions** (7.1+): in digests only, since core emails mentions as they happen

Core keeps sending its own emails (the post author's note email, mention emails); Axle Review sends what core does not. Notes saved outside REST, such as reviewer notes, get no core email.

**Slack**: one incoming webhook URL per site, stored in an option and never shown in full again. A message for each new reviewer note and each publish past the gate. Failures are kept for Site Health and fire `axle_review_slack_failed`.

## Hooks

### Filters

| Hook | Use |
| --- | --- |
| `axle_review_capability` | `( string $capability, int $post_id )`. Who may create and revoke links for a post, checked as a meta capability. Default `edit_post`. An empty value keeps the default |
| `axle_review_fingerprint_fields` | `( string[] $keys, WP_Post $post )`. Custom fields an approval covers, besides the page template, the Yoast and Rank Math SEO fields and fields registered with `show_in_rest` |
| `axle_review_fingerprint_taxonomies` | `( string[] $names, WP_Post $post )`. Taxonomies whose terms an approval covers. Default the public ones |
| `axle_review_change_merge_live_edits` | `( bool $merge, WP_Post $copy, WP_Post $original )`. Whether publishing a change keeps edits made to the live page meanwhile. False asks to replace or cancel. Default true |
| `axle_review_launch_draft_limit` | `( int $limit )`. How many of the most recently edited drafts the Make a launch form lists. Default 100, between 10 and 500 |
| `axle_review_launches_per_page` | `( int $per_page )`. How many launches one page of the launches table shows. Default 20, between 1 and 200 |
| `axle_review_merge_max_cells` | `( int $cells )`. The largest block table the merge builds: blocks in the copy's starting text times the longer of the two other lists. Past it, publishing replaces the live page. Default 1000000, between 10000 and 4000000 |
| `axle_review_conflict_value_length` | `( int $length )`. How many characters of a custom field's value the live-edits dialog shows next to a conflict. Default 120, between 20 and 1000 |
| `axle_review_publish_when_capability` | `( string $capability )`. Meta capability, checked against the post, to arm it and for it to publish. Default `publish_post` |
| `axle_review_publish_when_horizon` | `( int $seconds )`. How far ahead a post can be armed. Default 30 days, between 1 hour and 1 year |
| `axle_review_publish_cancelled_subject` | `( string $subject, WP_Post $post, string $reason )`. The subject of the email sent when an armed post did not publish |
| `axle_review_publish_cancelled_message` | `( string $message, WP_Post $post, string $reason )`. The body of that email |
| `axle_review_change_merge_plan` | `( array $plan, WP_Post $copy, WP_Post $original )`. What publishing will keep and which parts clash: `kept`, `conflicts`, `open`, `keep`, `parts` |
| `axle_review_snapshot_text_limit` | `( int $limit )`. Characters of each block kept in a went-live snapshot. Default 400 |
| `axle_review_snapshot_max_blocks` | `( int $max )`. Blocks kept in a snapshot. Default 400 |
| `axle_review_record_went_live` | `( bool $record, WP_Post $post )`. Whether the text of a post is kept as it goes live. Default true only for a post that had a review link |
| `axle_review_went_live_report` | `( array $report, WP_Post $post )`. The report of what went live next to what was approved |
| `axle_review_launch_max_posts` | `( int $max )`. Posts in one launch. Default 50, at least 2 |
| `axle_review_launch_holds` | `( bool $hold, WP_Post $post )`. Whether an unapproved launch holds back its posts at the gate. Default true |
| `axle_review_gate_launch_message` | `( string $message, array $launch, WP_Post $post )`. The message when a launch holds a post back |
| `axle_review_codes_kept` | `( int $count )`. How many of the latest email codes work at once. Default 2, 1 to 5 |
| `axle_review_link_fail_ceiling` | `( int $ceiling )`. Wrong codes or passwords from all visitors together that lock a link for 15 minutes. Default ten times `axle_review_code_max_tries`, 5 to 500 |
| `axle_review_gate_page` | `( array $args, string $state )`. What the code, password and refused-link page shows, before `guest_page()` prints it |
| `axle_review_change_source_statuses` | `( string[] $statuses )`. Statuses that can be changed through a working copy. Default `publish` |
| `axle_review_change_copy_args` | `( array $args, WP_Post $post )`. The fields of a new working copy before `wp_insert_post()` |
| `axle_review_change_skip_meta` | `( string[] $keys )`. Meta keys (or prefixes ending in `*`) kept out of the copy and the merge |
| `axle_review_change_merge_terms` | `( bool $merge, WP_Post $copy, WP_Post $original )`. Also take the copy's terms. Default false |
| `axle_review_change_use_merge_message` | `( string $message )`. What someone sees when they publish a working copy directly |
| `axle_review_inbox_capability` | `( string $capability )`. Who sees Dashboard > Notes and its Review links view. Default `edit_posts` |
| `axle_review_settings_capability` | `( string $capability )`. Who changes the settings and pauses links. Default `manage_options` |
| `axle_review_gate_override_capability` | `( string $capability )`. Who may publish past the gate with a reason. Default `edit_others_posts` |
| `axle_review_post_types` | `( string[] $types )`. Post types with links, the gate and the Notes column. Default: types with Notes support. Unknown types are dropped |
| `axle_review_expiry_choices` | `( array $choices )`. Seconds => label for new links. Choices under a minute or over the maximum are dropped |
| `axle_review_default_expiry` | `( int $seconds )`. Default 7 days (the setting). Clamped to the maximum |
| `axle_review_max_expiry` | `( int $seconds )`. Default 30 days, at least one hour |
| `axle_review_default_max_views` | `( int $views )`. Default 0 (unlimited), from the setting |
| `axle_review_code_length` | `( int $digits )`. Default 6, 4 to 10 |
| `axle_review_code_ttl` | `( int $seconds )`. Default 600, 60 to 3600 |
| `axle_review_code_max_tries` | `( int $tries )`. Wrong codes or passwords before a 15-minute lockout. Default 5, 1 to 20 |
| `axle_review_session_ttl` | `( int $seconds )`. Default 12 hours, 5 minutes to 30 days. The link's expiry still ends it |
| `axle_review_note_max_length` | `( int $characters )`. Default 2000, 1 to 20000 |
| `axle_review_notes_per_link_per_hour` | `( int $limit )`. Default 30, 1 to 1000 |
| `axle_review_min_seconds` | `( int $seconds )`. Least time between the page loading and a note. Default 3, 0 to 60 |
| `axle_review_guest_sees_others` | `( bool $share, int $link_id )`. Whether a reviewer sees other reviewers' notes. Default: the link's setting, off |
| `axle_review_kill_link_on_status` | `( string[] $statuses )`. Post statuses that revoke a post's links. Default `publish`, `private`, `trash` |
| `axle_review_note_content` | `( string $text, array $args )`. A reviewer's note before it is saved. Tags are stripped again after |
| `axle_review_anchor` | `( array\|null $resolved, WP_Comment $note, array $anchor, array $blocks )`. Where a reviewer note goes: `path`, `orphan`. Null leaves it unattached |
| `axle_review_note_id_shape` | `( string $shape )`. `scalar` or `array` for a block with no notes yet. Default `array` on 7.1+, else `scalar` |
| `axle_review_gate_enabled` | `( bool $enabled, WP_Post $post )`. Whether the gate applies to a post |
| `axle_review_gate_new_posts` | `( bool $check, WP_Post $post, string $source )`. Whether the gate checks a post published in its first save. `$source` is `rest`, `xmlrpc` or `code`. Default true for the first two. The post's ID is 0 |
| `axle_review_gate_counts_note` | `( bool $counts, WP_Comment $note, WP_Post $post )`. Whether one open note holds publishing back |
| `axle_review_gate_message` | `( string $message, int $count, WP_Post $post )`. The error and notice text |
| `axle_review_state_text` | `( string $text, array $counts )`. The one-line review state, such as "2 of 3 approved". Empty when nobody was asked |
| `axle_review_gate_min_approvals` | `( int $required )`. Approvals the gate wants. Default from the setting, 0, clamped to 0 to 20 |
| `axle_review_gate_required_teams` | `( string[] $teams, WP_Post|null $post )`. The teams that must each approve. Default from the setting, at most 10 names of at most 40 characters. An empty list asks for none |
| `axle_review_gate_fresh_only` | `( bool $fresh_only )`. Whether approvals of an older version stop counting. Default from the setting, true |
| `axle_review_gate_approvals_message` | `( string $message, array $count, WP_Post $post )`. The error and notice text when approvals are missing |
| `axle_review_link_can_decide` | `( bool $allowed, array $link )`. Whether a link may approve or ask for changes. Default: the link lets the reviewer leave notes |
| `axle_review_decisions_per_link_per_hour` | `( int $limit )`. Default 20, 1 to 200 |
| `axle_review_reask_days` | `( int $days )`. The least a link has left after Ask again. Default 3, 1 to 30 |
| `axle_review_visit_changes` | `( array\|null $changes, array $link, WP_Post $post )`. What the review page shows as changed since the last visit |
| `axle_review_inbox_views` | `( array $views )`. Key => label. Unknown keys are ignored; remove a key to hide a view |
| `axle_review_inbox_per_page` | `( int $per_page )`. Default 20, 1 to 100 |
| `axle_review_notify_recipients` | `( int[] $user_ids, string $event, array $context )`. `guest_note` or `reply`. Each user's preference still applies |
| `axle_review_digest_schedule` | `( int $hour )`. Site-time hour of the daily digest. Default 8, 0 to 23. Read when the event is scheduled |
| `axle_review_email_subject` | `( string $subject, string $event, array $context )`. `code`, `link`, `guest_note`, `reply`, `digest`. Empty keeps the default |
| `axle_review_email_message` | `( string $message, string $event, array $context )`. Plain text body. Empty keeps the default |
| `axle_review_slack_payload` | `( array $payload, string $event, array $context )`. The JSON sent to Slack. An empty array sends nothing |
| `axle_review_event_retention_days` | `( int $days )`. Link activity kept. Default 90, at least 1 |
| `axle_review_anonymize_ip` | `( bool $anonymize )`. Default true: `wp_privacy_anonymize_ip()` |
| `axle_review_review_headers` | `( array $headers )`. Headers on review pages. `Cache-Control` and `X-Robots-Tag` are always kept |
| `axle_review_toolbar_strings` | `( array $strings )`. Toolbar and popover text by key. Missing or empty keys keep the default |
| `axle_review_denied_message` | `( string $message, string $reason )`. `unknown`, `expired`, `used`, `revoked`, `paused` |
| `axle_review_editor_poll_seconds` | `( int $seconds )`. How often an open editor checks for new reviewer notes. Default 20, 5 to 600 |
| `axle_review_erase_deletes_notes` | `( bool $delete, string $email )`. Whether the privacy eraser deletes a reviewer's notes instead of anonymising them. Default false |
| `axle_review_delete_guest_notes_on_uninstall` | `( bool $delete )`. Whether uninstalling deletes reviewer notes. Default false: they are core Notes |

Example: let reviewers see each other's notes on every link, and keep links alive after publishing for a post-launch check.

```php
add_filter( 'axle_review_guest_sees_others', '__return_true' );
add_filter( 'axle_review_kill_link_on_status', function ( $statuses ) {
	return array_diff( $statuses, array( 'publish' ) );
} );
```

### Actions

| Hook | Fires |
| --- | --- |
| `axle_review_link_created` | `( array $link, string $url )` after a link was made |
| `axle_review_link_opened` | `( array $link, array $session )` when a session started |
| `axle_review_link_used_up` | `( array $link )` when a link reached its view limit |
| `axle_review_link_revoked` | `( array $link, int $by )` after a link was revoked. `$by` is 0 when publishing, trashing or deleting the creator did it |
| `axle_review_links_paused` | `( int $user_id )` after every link was paused (site or network) |
| `axle_review_links_resumed` | `( int $user_id )` after links were resumed |
| `axle_review_code_sent` | `( array $link )` after an email code was sent |
| `axle_review_code_failed` | `( array $link )` after a wrong or expired code |
| `axle_review_link_guessing` | `( array $link )` when one visitor failed a link's code or password as often as the limit allows and its creator was told |
| `axle_review_change_requested` | `( int $copy_id, int $original_id, int $user_id )` after a working copy was made |
| `axle_review_change_published` | `( int $original_id, int $copy_id, int $user_id, array $info )` after a copy was merged. `$info`: `notes` moved, `revision` kept as undo (0 when revisions are off) |
| `axle_review_change_discarded` | `( int $copy_id, int $original_id, int $user_id )` after a copy was discarded |
| `axle_review_change_live_edits_kept` | `( int $original_id, int $copy_id, int $kept, array $conflicts )` after a change went live and kept edits made to the live page meanwhile. Each conflict has the side chosen in `choice` |
| `axle_review_went_live_recorded` | `( WP_Post $post )` after the text of a post was kept as it went live |
| `axle_review_post_teams_saved` | `( int $post_id, string[] $teams )` after the team list of one post was saved |
| `axle_review_publish_armed` | `( int $post_id, int $at, int $user_id )` after a post was armed to publish when approved |
| `axle_review_publish_disarmed` | `( int $post_id, string $reason )` after the arming was taken off: `cancelled`, `published`, `status` or `blocked` |
| `axle_review_published_when_approved` | `( WP_Post $post, int $user_id )` after an armed post published itself |
| `axle_review_publish_cancelled` | `( WP_Post $post, string $reason, int $user_id )` when an armed post did not publish because a check failed |
| `axle_review_launch_created` | `( array $launch, string $url )` after a launch was made. The address is shown once |
| `axle_review_launch_revoked` | `( array $launch, int $by )` after a launch and its links were revoked |
| `axle_review_gate_launch_blocked` | `( WP_Post $post, array $launch, string $to )` when a launch held back one of its posts |
| `axle_review_links_view_after` | `()` at the end of the Review links view, for sections added by other code |
| `axle_review_change_undone` | `( int $post_id, int $user_id )` after the last published change was undone |
| `axle_review_access_denied` | `( string $reason, array\|null $link )` when a link was refused |
| `axle_review_guest_note_created` | `( WP_Comment $note, array $link )` after a reviewer note or reply was saved |
| `axle_review_guest_note_attached` | `( WP_Comment $note, array $attached )` after it went on its block: `path`, `orphan` |
| `axle_review_guest_note_orphaned` | `( WP_Comment $note, array $anchor )` when its block was gone |
| `axle_review_note_resolved` | `( WP_Comment $note, int $user_id )` after a resolve from the inbox, an ability or WP-CLI |
| `axle_review_note_reopened` | `( WP_Comment $note, int $user_id )` after a reopen from the same places |
| `axle_review_gate_blocked` | `( WP_Post $post, WP_Comment[] $notes, string $to )` when open notes held publishing back |
| `axle_review_approved` | `( array $link, WP_Post $post, string $previous )` after a reviewer approved. `$previous` is their earlier answer, empty for the first |
| `axle_review_changes_requested` | `( array $link, WP_Post $post, string $previous )` after a reviewer asked for changes |
| `axle_review_approval_outdated` | `( array $link, WP_Post $post, array $changes )` once, when a post was edited after an approval |
| `axle_review_reask_sent` | `( array $link, int $by, bool $emailed )` after a reviewer was asked to look again |
| `axle_review_gate_approvals_blocked` | `( WP_Post $post, array $approvals, string $to )` when too few approvals held publishing back. The ID is 0 for a new post that REST refused or an app sent as published |
| `axle_review_gate_overridden` | `( WP_Post $post, int $user_id, string $reason, WP_Comment[] $notes, ?array $approvals )` after someone chose to publish anyway. `$approvals` is the missing approvals, or null |
| `axle_review_digest_sent` | `( int $user_id, array $items )` after a digest email |
| `axle_review_slack_failed` | `( array\|WP_Error $response, string $event )` when Slack refused a message |

### JavaScript (`wp.hooks`)

Read when used, so scripts that load later can hook in.

| Hook | Type | Where | Use |
| --- | --- | --- | --- |
| `axleReview.expiryChoices` | filter | editor panel | `( { value, label }[] choices )`. Read each time the panel opens |
| `axleReview.changeRequested` | action | editor panel | `( result )` after a working copy was made |
| `axleReview.changePublished` | action | editor panel | `( result )` after a change was published |
| `axleReview.blockSelector` | filter | review page | `( string selector )`. Which elements count as a block in note mode. Only elements the review render marked can match |
| `axleReview.popoverFields` | filter | review page | `( string[] fields, config )`. From `name`, `email`, `note`. The note is always there; email is left out on email-locked links |
| `axleReview.inboxColumns` | filter | Dashboard > Notes | `( string[] columns )`. Columns to show. The note column always stays |
| `axleReview.linkCreated` | action | editor panel | `( result )` with `url`, `link`, `emailed` |
| `axleReview.noteSubmitted` | action | review page | `( response, element )` after a note or reply was saved |
| `axleReview.decisionSubmitted` | action | review page | `( decision )` after the reviewer approved or asked for changes |
| `axleReview.changesBar` | filter | review page | `( changes )`. What the "changed since your visit" bar lists: `changed`, `added`, `removed`, `meta` |
| `axleReview.askedAgain` | action | editor panel | `( result )` with `url`, `emailed`, `link` after a reviewer was asked again |
| `axleReview.noteAttachedInEditor` | action | editor | `( { id, clientId } )` after a reviewer note was put on its block in an open editor |

```js
wp.hooks.addFilter( 'axleReview.blockSelector', 'my-site', () => '[data-axr-name="core/paragraph"], [data-axr-name="core/image"]' );
```

## Abilities

On WordPress 6.9 and later Axle Review registers [abilities](https://developer.wordpress.org/apis/abilities/) in the `axle-review` category, for AI agents through the [MCP adapter](https://github.com/WordPress/mcp-adapter) and anything else through `/wp-abilities/v1/`. Each is marked public. They check the same capabilities as the screens. No ability pauses links, changes settings, publishes past the gate (publishing a change obeys the gate) or approves a draft: only a reviewer can approve, through their own link.

| Ability | Does | Needs |
| --- | --- | --- |
| `axle-review/list-notes` | Read-only. Notes with `status` (unresolved, resolved, all), `post`, `post_type`, `mentions` (user ID, 7.1+), `guests`, `since`, `page`, `per_page` | the inbox capability; rows filtered by `edit_post` |
| `axle-review/get-note-thread` | Read-only. `id`: the note, replies, the block it is on (name, path, text) and the resolve/reopen history | `edit_post` on its post |
| `axle-review/add-note` | `post`, `text`, and `block` (a path such as `2` or `2.0`) or `match` (text the block contains), or `reply_to`. `mentions` (user IDs) writes core mention chips on 7.1+. The note is by the current user | `edit_post` |
| `axle-review/resolve-note` | Idempotent. `id` | `edit_post` on its post |
| `axle-review/reopen-note` | Idempotent. `id` | `edit_post` on its post |
| `axle-review/get-publish-readiness` | Read-only. `post`: open notes, missing approvals, and whether the gate would hold it back | `edit_post` |
| `axle-review/get-review-state` | Read-only. `post`: each reviewer's decision, name, comment and time, whether it is out of date, and which blocks changed since | `edit_post` |
| `axle-review/list-review-links` | Read-only. `post`, `status` | the inbox capability; rows filtered by the share capability |
| `axle-review/create-review-link` | `post`, `label`, `expires`, `max_views`, `email`, `allow_notes`. Returns the URL once | the share capability on the post |
| `axle-review/revoke-review-link` | Destructive, idempotent. `id` | the share capability on the link's post |
| `axle-review/request-change-review` | `post`: makes a working copy of a published post. Not destructive | `edit_post` on the live post (the share capability) and the type's `create_posts` |
| `axle-review/publish-change` | Destructive, not idempotent. `post` (the copy), `overwrite`: merges the copy into the live post after the gate. The old version is kept for the undo | `edit_post` on both posts and the type's `publish_posts` |
| `axle-review/discard-change` | Destructive, idempotent. `post` (the copy): deletes it and its links | `delete_post` on the copy |
| `axle-review/undo-change` | Destructive. `post` (the live post), `overwrite`: puts back what was there before the last published change | `edit_post` and the type's `publish_posts` |

## REST routes

Under `/wp-json/axle-review/v1/`:

| Route | For |
| --- | --- |
| `GET`, `POST /guest/notes`, `POST /guest/ping` | the review page. Session cookie plus `X-Axle-Review-Nonce` |
| `GET`, `POST /links?post=`, `DELETE /links/<id>`, `GET /links/<id>/activity`, `POST /links/revoke-all` | the editor panel. The share capability |
| `GET /notes/pending?post=`, `GET /gate?post=`, `GET /review?post=`, `POST /gate/override` | the editor. `edit_post`; the override also needs the override capability |
| `GET`, `POST`, `DELETE /publish-when-approved` | what a post is armed for, arming it (`post`, `at`), and cancelling. `GET` and `DELETE` need `edit_post`; `POST` needs the publish capability for that post |
| `GET /changes?post=`, `POST /changes`, `POST /changes/publish`, `POST /changes/discard`, `POST /changes/undo` | the editor panel. Each checks the post it touches (see Review a change to a live page) |
| `GET /changes/plan?post=<copy>` | the editor panel. What publishing would keep from edits to the live page, and the parts both sides changed. Needs to publish the copy |
| `GET /went-live?post=` | the editor panel of a published post. `edit_post` |
| `POST /links/<id>/ask-again` | the editor panel. The share capability on the link's post |
| `POST /guest/decision` | the review page. Same session and nonce as notes |

## WP-CLI

```sh
wp axle-review link create <post> [--label=<label>] [--expires=7d] [--views=1] [--email=<email>] [--password[=<password>]] [--no-notes] [--send-to=<email>] [--porcelain]
wp axle-review link list [--post=<id>] [--status=active|used|expired|revoked] [--format=<format>]
wp axle-review link revoke <id>... [--post=<id>]
wp axle-review link ask-again <id> [--porcelain]   # new URL for a reviewer who answered; emailed when the link has an address
wp axle-review review status <post> [--format=<format>]
wp axle-review review went-live <post> [--format=<format>]   # each approval next to what went live
wp axle-review review teams <post> [<team>...] [--clear]     # the teams that must approve one post
wp axle-review launch create <name> <post>... [--expires=<days>]
wp axle-review launch list|status|revoke
wp axle-review publish arm <post> --at=<time>   # go live then, if approved (run as a user who can publish it)
wp axle-review publish status|cancel <post>
wp axle-review change request <post> [--porcelain]   # a working copy of a published post
wp axle-review change list [--format=<format>]
wp axle-review change plan <copy> [--format=<format>]  # what publishing would keep from live edits, and what clashes
wp axle-review change publish <copy> [--overwrite] [--keep-live=<ids>]  # merge the copy into the live post (the gate applies)
wp axle-review change discard <copy>
wp axle-review change undo <post> [--overwrite]       # put back what was there before the last published change
wp axle-review link activity <id> [--format=<format>]
wp axle-review link pause
wp axle-review link resume
wp axle-review notes list [--status=unresolved|resolved|all] [--post=<id>] [--mentions=<user>] [--guests] [--format=<format>]
wp axle-review notes show <id> [--format=json|yaml]
wp axle-review notes add <post> --text=<text> [--block=<path>] [--match=<text>] [--reply-to=<id>] --user=<user>
wp axle-review notes resolve <id>... --user=<user>
wp axle-review notes reopen <id>... --user=<user>
wp axle-review notes reattach <post>
wp axle-review gate check <post> [--format=<format>]   # exits 1 when the gate would hold the post back
wp axle-review digest send [--user=<user>] [--frequency=hourly|daily]
wp axle-review prune
```

`--expires` takes `90m`, `12h`, `7d`, `2w` or seconds. A bare `--password` reads the password from STDIN.

## Site Health

Critical when the tables are missing. Recommended when:

- active links live longer than 30 days (a filter raised the maximum)
- the last Slack message failed
- a page cache served a review page twice in the last week. Each page render has an ID that the toolbar reports once
- the gate holds back drafts that have not changed in two weeks
- a working copy points to a post that is gone or no longer published

## Data

| Where | Contents |
| --- | --- |
| `{prefix}axle_review_links` table | One row per link: post, token hash, label, creator, created, expires, view limit, views, email (for codes), password hash, notes allowed, sharing, revoked when and by whom, last opened. Sign-off adds the reviewer's name, decision, comment, when, the mirrored note, when the approval went out of date, when they were asked again, and the snapshots of what they saw (hashes only, no text) |
| `{prefix}axle_review_events` table | Link activity: `open`, `code_sent`, `code_ok`, `code_fail`, `password_fail`, `guess_alert`, `note`, `reply_seen`, `denied`, `decision`, with the time, anonymised IP, browser family and note ID. Kept 90 days |
| Comment meta on reviewer notes | `_axr_link_id`, `_axr_anchor` (path, hash, block name, quote), `_axr_pending_attach`, `_axr_email_verified`, `_axr_session` (to find a reviewer's own threads), `_axr_orphaned`, `_axr_decision` (on the note that mirrors an answer), `_axr_approved_text` (the text of the post as it was approved) |
| Post meta | `_axr_change_of` (on a working copy: its live post), `_axr_change_copy` (on a live post: its copy), `_axr_change_base` (hash of the live post when the copy was made), `_axr_change_base_meta` (hashes of its custom fields then), `_axr_change_base_content` (its title, excerpt and content then, for the merge), `_axr_change_undo` (JSON: what Undo puts back), `_axr_went_live` (the text of the post as it went live) |
| `{prefix}axle_review_launches` table | One row per launch: name, token hash, the posts and their links, creator, created, expires, revoked |
| User meta | `axle_review_notify` (instant, hourly, daily, off), `axle_review_inbox_seen`, `axle_review_digest_sent`, `axle_review_steps_dismissed` |
| Options | `axle_review_settings`, `axle_review_paused`, `axle_review_slack` (webhook), `axle_review_slack_status`, `axle_review_cache_warning`, `axle_review_db_version`; site option `axle_review_network_paused` |
| Transients | Email codes (the last two), failure counters, a guessing-alert guard, page render IDs, gate overrides |
| Cron | `axle_review_prune` (daily), `axle_review_digest_hourly`, `axle_review_digest_daily` |

Uninstalling drops the three tables and deletes the options, user meta, comment meta, the post meta above (working copies stay as ordinary drafts), transients and cron events, on every site of a network. Reviewer notes stay, since they are core Notes now; `axle_review_delete_guest_notes_on_uninstall` deletes them.

## Privacy

- **Tools > Export Personal Data** by email: a reviewer's notes, and the links locked to that address with their name, answer, comment and activity
- **Tools > Erase Personal Data**: reviewer notes keep their text, with the name and email replaced by "Reviewer" (`axle_review_erase_deletes_notes` deletes them instead); links locked to the address are revoked and forget the address, the name and the comment; their activity is deleted
- **Settings > Privacy** gets suggested text
- The code and password gate sets the cookies `axr_<link id>` and `axr_step_<link id>` (see Review links); the suggested text says so
- Publishing a change writes a count of approving reviewers, not their names, so erasing a reviewer's data stays complete
- The text snapshot of an approval lives on the reviewer's note, so erasing the note erases it
- IP addresses are anonymised before they are stored, and only the browser family is kept, never the user agent

## Limits

- Reviewers cannot mention site users, and cannot leave inline notes on a text selection; a selection travels as a quote in the note.
- On WordPress 6.9 and 7.0 a block holds one note thread. A reviewer note on a block that already has one goes on the first block without one.
- Notes need content made of blocks. A page built with Elementor or Bricks can be shared and read, but not noted.
- Blocks that list posts only show public posts on a review page. A block that shows other private data, such as a list of users, still shows it to reviewers.
- An approval covers the blocks, title, excerpt and featured image. It does not cover post meta, terms, the slug or the date.
- Ask again changes the link's URL, so the old one stops working.
- The editor watcher asks for reviewer notes every 20 seconds, and only while the post has a live link and the tab is visible. Real-time collaboration in core is not covered yet.
- A working copy is made from blocks, post meta and the featured image. Terms stay with the live post. Notes on a block the change rewrote stay on the live post without a block. Undo does not move Notes back.
- Notes on templates and the Site Editor are not supported, as in core.
