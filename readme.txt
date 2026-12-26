=== Arcio - AI Internal Linking ===
Contributors: arcio, gent3861
Tags: internal links, seo, internal linking, ai, link building
Requires at least: 6.0
Tested up to: 7.2
Stable tag: 3.2.5
Requires PHP: 8.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find internal links between WordPress posts with AI. Review each phrase and destination before you apply a link. Includes 10 free analyses a month.

== Description ==

Arcio suggests links between posts and pages you have already published. It finds words in an article that could take a reader to a useful next page. You can check the destination and the reason for each suggestion before changing a post.

For example, a garden guide might say “Run a soil test before you add fertilizer.” If you have a separate guide to testing garden soil, Arcio could suggest linking the words “soil test” to that guide.

**Find your first link**

1. Connect Arcio through Freemius to use the managed AI service. The free plan includes 10 analyses per month. You do not need your own AI key.
2. Open **Arcio > Process Posts**. Select two related published articles and choose **Process Selected Posts**. Arcio prepares the summaries first so each article can serve as a destination for the other.
3. Open **Arcio > Suggestions**. Check the phrase, destination and explanation. Choose **Approve**, then **Apply Link** when you want the edit published. Reject a suggestion if the link would distract the reader.

**Review and control**

* Set a confidence threshold, limit links per post and control how close links can appear.
* Inspect link health and look for articles with no incoming internal links.
* Keep the default two-step review or enable **Apply on approval** in **Settings > Link Insertion**. With that option enabled, confirming an approval can edit one or more published posts.
* Use **Revert** to remove a matching applied link. Arcio skips ambiguous matches. Check the post manually if someone edited the link or its destination changed. The daily cleanup can remove the Revert action 90 days after a link is applied.

**Monthly allowances**

* Free includes 10 analyses.
* Starter includes 100 analyses.
* Growth includes 500 analyses.
* Pro includes 1,000 analyses.
* Scale includes 5,000 analyses.

[Compare plans](https://getarcio.com/#pricing) · [Documentation](https://getarcio.com/documentation/) · [Support](https://wordpress.org/support/plugin/arcio/)

== Installation ==

1. Check that your site runs WordPress 6.0 or later and PHP 8.2 or later.
2. In **Plugins > Add New**, search for **Arcio** and choose **Install Now**. You can also choose **Upload Plugin** and select the plugin ZIP.
3. Choose **Activate**. Review the Freemius connection screen and the data described under External services. Connect to use managed AI, including free analyses. If you skip, you can review existing suggestions and connect later from the Arcio dashboard.
4. Open **Arcio > Process Posts** and select two related published posts without passwords. Choose **Process Selected Posts**, then review the results in **Arcio > Suggestions**.

== Frequently Asked Questions ==

= What counts as an analysis? =

One completed analysis of one post uses one credit, even when there are no new suggestions. Creating or refreshing summaries does not use analysis credits. If there is no other eligible destination, Arcio can prepare the post and wait for you to add another. A reported analysis failure releases the local credit. If the connection drops, refresh the page to check the outcome before trying again.

= When does the allowance reset? =

The counter resets on the first day of the month in UTC. Arcio uses the local site count and applies account limits when the service supplies them. Service request limits can also affect availability.

= Why did I get no suggestions? =

Check that at least two related articles are published, accessible without a password and selected for processing. A completed run may have found no useful new links. Arcio checks for existing suggestions, considers your confidence and spacing settings, and skips phrases it cannot place reliably.

= Can analysis change a published post? =

Analysis only proposes links. By default, approval saves a decision and **Apply Link** edits the post. With **Apply on approval** enabled, an approval confirmation can apply links, including bulk approvals. Read the result for each post. WordPress can also keep a revision if your site and post type support revisions.

= What happens when I deactivate Arcio? =

Applied links are standard HTML and remain in your content. Deactivation keeps Arcio's local tables. Uninstalling removes those tables, including the suggestion history. Back up your site before uninstalling.

= What data leaves my site? =

Review the external services below before connecting. Titles and text can contain personal information. Arcio stores summaries, search embeddings and suggestions locally. Arcio also writes diagnostic logs locally. Review them for sensitive data before sharing.

== Screenshots ==

1. Dashboard with analysis usage and links to review.
2. Suggestions with the proposed phrase, destination and explanation.
3. Link Insertion settings for approval, spacing and link limits.
4. Process Posts with two related articles selected.

== Changelog ==

= 3.2.5 =
* Preserve backslashes and block content when applying and reverting links. Skip partial words, protected text and ambiguous placements.
* Prepare selected summaries before analysis. Keep indexing free and explain when a second destination is needed.
* Count simultaneous analyses correctly when a new month starts.
* Report newly saved suggestions and distinguish completed analyses from failed requests. Retry known failures without replaying successful posts.
* Require review before editing posts. The optional Apply on approval setting now asks for confirmation and includes bulk approvals.
* Clarify the service connection, usage and privacy notices. Show the same processing controls with compressed and development styles.
* Reach articles beyond the first 200 posts. Recheck visibility before queued search updates and keep the search endpoints compatible with PHP 8.6.

= 3.2.4 =
* Updated: Semantic embeddings now use Google's gemini-embedding-2 model (768 dimensions). Google shut down the previous model, text-embedding-004.
* Added: Embeddings stored with an older model are rebuilt automatically in small background batches, with a progress notice for admins. Old embeddings are kept until each one is replaced and are left out of semantic search in the meantime. If the AI service is unavailable, the job pauses and retries later.
* Added: The plugin now tags each analysis and sends license and plan identifiers with AI requests, so the Arcio service can count analyses per account across all your sites. If the service reports account usage, the plugin shows it and stops new analyses when the account limit is reached.
* Fixed: Upgrade messages promised a $4.99 plan and unlimited usage. They now match the actual plans: Starter $9.99/month for 100 analyses, Growth 500, Pro 1,000, Scale 5,000.
* Fixed: A temporary AI service outage was reported as "monthly limit reached". It now says the service is temporarily unavailable.
* Fixed: The fallback pricing link pointed to a page that does not exist.

= 3.2.3 =
* Compatibility: Minimum required PHP version is now correctly declared as 8.2 — the plugin's code already required it, but the previous declaration of 7.4 allowed activation on servers where the plugin could not run. WordPress now blocks installation on older PHP instead.
* Fixed: Loading the plugin on a PHP version older than 8.2 (for example via WP-CLI using a different PHP binary) now shows an admin notice instead of causing a fatal error.

= 3.2.2 =
* Security: Debug log file now uses an unpredictable filename and stronger server access rules (adds Apache 2.4 `Require all denied`), preventing direct download on hosts that ignore `.htaccess`.
* Security: Password-protected posts are no longer embedded for semantic search and can no longer appear in search candidates; embeddings are purged when a post is unpublished, trashed, or password-protected.
* Security: Hardened admin-screen error tooltips and upgrade links against markup injection; relay error messages are sanitized on receipt.
* Security: Reverting a suggestion now re-checks per-post edit permission, matching all other actions.
* Fixed: Cold-cache semantic search no longer generates the same embedding twice; index statistics are cached briefly to reduce load.

= 3.2.1 =
* Fixed: Plugin incorrectly showed as the free version with an upgrade prompt after activating a Pro license, since it was configured to expect a separate downloadable Pro package that doesn't exist. Pro now unlocks in place, no separate download needed.
* Updated: Bundled Freemius SDK to 2.13.2 (from 2.13.0) — includes a license-sync cron race-condition fix, multisite opt-in fix, PHP 8.5 compatibility, and hardened direct file-access checks.

= 3.1.9 =
* Fixed: Premium license status was never recognized after upgrading — the plugin checked a code-package flag instead of the actual license, so paying customers kept seeing free-plan quota limits and upgrade prompts. License status now unlocks correctly as soon as it syncs, no reinstall needed.

= 3.1.8 =
* Compatibility: Tested up to WordPress 7.0.
* Security: Suggestions list filter, search, and sort parameters now require a verified nonce before being read; filter, sort, and pagination links carry the nonce automatically.
* Security: Added an explicit capability check to the Suggestions admin page.
* Security: Status filter links are now escaped at output with wp_kses().
* Removed: Deprecated OpenRouter client class — the plugin only communicates with the Arcio relay.
* Removed: Unused Gemini API endpoint constant.
* Removed: set_time_limit() calls from AJAX handlers.
* Improved: Admin page scripts moved to dedicated .js files loaded via wp_enqueue_script() — no output buffering.
* Removed: Temporary fatal-error debug instrumentation from AJAX handlers — errors now route through the standard plugin logger.
* Updated: Bulk-operation confirmation dialogs and admin copy now reflect managed AI plan quotas instead of legacy token/cost estimates.
* Clarified: External services disclosure now accurately states that Google Gemini is reached via the Arcio relay, never directly from the plugin.

= 3.1.7 =
* Fixed: Converted line endings from CRLF to LF to resolve strict plugin header parsing issues.

= 3.1.6 =
* Fixed: Formatted plugin header to comply with strict WordPress parsing rules.

= 3.1.5 =
* Fixed: Updated Terms of Service and Privacy Policy links to comply with WordPress directory guidelines.

= 3.1.4 =
* Security: Implemented strict nonce verification across all AJAX actions to prevent CSRF attacks.
* Security: Improved sanitization and validation for API relay payload signatures.
* Improved: Refactored admin UI to use strictly enqueued external stylesheets and scripts, eliminating all inline styles.
* Improved: Ensured zero-error compatibility under strict `WP_DEBUG` environments for official repository standards.

= 3.1.2 =
* Migrated all AI processing to Arcio's managed relay — users no longer need an OpenRouter API key or any third-party AI account.
* Added: HMAC-signed authentication for relay requests using Freemius install credentials.
* Added: Server-side quota enforcement to prevent client-side bypass.
* Improved: Connection status caching reduces redundant relay pings.
* Removed: OpenRouter API key field, model selection UI, and related settings.
* Updated: Plan structure now uses graduated monthly analysis quotas (Free 10 / Starter 100 / Growth 500 / Pro 1,000 / Scale 5,000).

= 2.1.2 =
* Improved: Replaced wp_cache_flush() with targeted cache clear to avoid nuking Redis/Memcached on license changes.
* Improved: Freemius reset endpoint now restricted to dev mode only (WP_FS__DEV_MODE).
* Added: Freemius lifecycle hooks for license activation, deactivation, premium activation, and free reactivation.
* Added: Tabs navigation for Freemius Account/Pricing pages to reduce admin menu clutter.
* Added: Checkout trust signals (refund badge, customer reviews) on Freemius checkout overlay.
* Added: Custom opt-in connect screen message explaining data collection.
* Added: Arcio-specific deactivation survey reasons for better feedback.

= 2.1.1 =
* Fixed: Freemius license checks referenced wrong function name (arc_fs vs arcio_fs), causing Pro users to be treated as free.
* Fixed: CSRF vulnerability on Freemius reset endpoint — now requires nonce verification.
* Fixed: Race condition in monthly quota counter — uses atomic DB increment.
* Added: Freemius license/plan change hooks to clear cached premium status on upgrade/downgrade.
* Added: Stale monthly usage counter cleanup on license change.
* Added: Fallback upgrade URL when Freemius SDK is unavailable.
* Improved: Premium status check is now cached per-request to reduce redundant SDK calls.

= 2.0.0 =
* Current stable release.

= 1.6.0 =
* Fixed: All suggestion action buttons (Approve, Reject, Apply, Revert, Delete) were non-functional due to a CSS class mismatch between PHP and JavaScript.
* Fixed: Buttons did not update their state after a successful action.
* Fixed: "Apply Link" returned an "Invalid action type" error.
* Fixed: "Load Models" only populated the main model dropdown, not the indexing model dropdown.

= 1.5.0 =
* Fixed: Settings never saved due to mismatched form field names between JavaScript and PHP. All settings now save correctly.

= 1.4.0 =
* Fixed: Indexing errors now display a helpful tooltip instead of failing silently.
* Fixed: Clear error message when no model or API key is configured before indexing.
* Added: Public API key accessor for pre-flight validation checks.

= 1.3.0 =
* Removed legacy WP-Cron batch indexing system in favor of synchronous AJAX-based indexing.

== Upgrade Notice ==

= 3.2.5 =
Back up posts and review Apply on approval. This update protects new edits. Use a backup or revision to recover text affected by earlier versions.

= 3.2.4 =
Required for semantic search: Google retired the old embedding model. After updating, Arcio rebuilds stored embeddings in the background. Also corrects plan and pricing messages.

= 3.1.2 =
Major change: Arcio now uses a managed AI service. The OpenRouter API key field has been removed — no third-party accounts or API keys are needed. Existing users will be migrated automatically and the new free plan grants 10 analyses per month.

= 1.6.0 =
Critical fix: suggestion action buttons (Approve, Reject, Apply, etc.) were completely non-functional in previous versions. Update recommended.

== External services ==

**Freemius**

Arcio uses the Freemius SDK for registration, account management, licensing and checkout. Review the connection screen before opting in. Connecting can share site information such as the URL, software versions, installation identifiers, and your name and email. License actions and checkout exchange account and billing information with Freemius. You can skip registration and review existing suggestions locally. Managed AI requires a connected installation.

[Freemius terms](https://freemius.com/terms/) · [Freemius privacy](https://freemius.com/privacy/)

**Arcio managed AI service**

After connection, preparing summaries and running analysis send titles, article text and relevant context such as candidate summaries to getarcio.com. Saving a supported public post or rebuilding search embeddings can send the title and up to the first 300 words, including in the background. Requests can include installation, license, plan and usage identifiers for authentication and metering. Where supported, a completion or cancellation message updates usage.

[Arcio terms](https://getarcio.com/terms/) · [Arcio privacy](https://getarcio.com/privacy-policy/)

**Google Gemini**

The Arcio service forwards text to Google's Gemini API to prepare summaries, identify potential links, choose destinations and generate search embeddings during the operations described above. Arcio manages the AI credentials.

[Gemini API terms](https://ai.google.dev/gemini-api/terms) · [Google privacy](https://policies.google.com/privacy)
