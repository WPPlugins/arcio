=== Arcio - AI Internal Linking ===
Contributors: arcio, gent3861
Tags: internal links, seo, internal linking, ai, link building
Requires at least: 6.0
Tested up to: 7.0
Stable tag: 3.2.4
Requires PHP: 8.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-powered internal linking for WordPress. Find every missing internal link on your site and improve SEO in minutes — no API keys required.

== Description ==

Arcio analyzes your WordPress content with AI and suggests internal links that make genuine editorial sense. Unlike keyword-matching plugins, Arcio understands what your content is actually about and surfaces the contextual links a simple text-match could never find.

**No API keys. No model setup. No third-party accounts.** AI is included with every plan, including the free plan. Just install, activate, and start finding link opportunities.

**How it works:**

1. **Indexing.** Arcio reads each post on your site and builds a structured summary of its topics, themes, and intent. Summaries are stored locally in your WordPress database.
2. **Analysis.** When you run analysis on a post, Arcio compares it against every other post you've published and identifies the most relevant linking opportunities — with suggested anchor text, target URL, and a confidence score for each.
3. **Review.** You see every suggestion in your WordPress admin. Approve, reject, or apply with one click. Nothing changes in your published content until you decide to act.

**Key features:**

* **Managed AI included** — no API keys, no credits to top up, no third-party accounts. AI is bundled with every plan.
* **Semantic understanding** — Arcio analyzes meaning, not just keywords, so suggestions are contextually relevant.
* **Two-pass analysis** — efficient indexing followed by a deeper analysis pass for high-quality, low-cost suggestions.
* **Configurable confidence threshold** — tune suggestion quality to your standards.
* **Insertion guardrails** — set a maximum number of links per post, max links to the same target post, and minimum word distance between links.
* **Orphan post detection** — find posts on your site with zero incoming internal links.
* **Link health monitoring** — see broken internal links and post index status from a single dashboard.
* **One-click suggestion management** — approve, reject, apply, revert, or delete each suggestion individually, or in bulk.
* **WordPress revisions integration** — every link insertion creates a revision so you can roll back changes safely.
* **Custom post type support** — works with posts, pages, and any custom post type.
* **Zero frontend impact** — no scripts or styles loaded on your site's frontend.

**Plans and quotas:**

Arcio meters by analyses per month. One analysis = running Arcio on one post or page.

* Free — 10 analyses per month
* Starter — 100 analyses per month
* Growth — 500 analyses per month
* Pro — 1,000 analyses per month
* Scale — 5,000 analyses per month

There are no site limits on any plan. Install Arcio on as many WordPress sites as you like — analyses are shared across all of them. Upgrade or downgrade at any time.

**Privacy:** Post titles and body text are sent to Arcio's managed AI service when you trigger an analysis. In addition, when a post or page is published or updated, its title and a short excerpt (roughly the first 300 words) are sent to generate a semantic embedding used for finding related content. No personal user data is transmitted. Content is processed in real time and is not permanently stored, logged, or sold. See the full privacy policy at https://getarcio.com/privacy-policy/.

== Installation ==

1. From your WordPress dashboard, go to **Plugins > Add New** and search for "Arcio".
2. Click **Install Now**, then **Activate**.
3. Go to the **Arcio** menu in your WordPress admin sidebar.
4. (Optional) Sign up for a free Arcio account when prompted to enable cloud analysis. No credit card required.
5. Click **Index Posts** to build summaries of your existing content.
6. Pick a post and run analysis. Review the suggestions, approve the ones you want, and apply them.

That's it. No API keys to manage, no models to choose, no credits to top up.

**Manual install:**

1. Download the plugin ZIP from https://wordpress.org/plugins/arcio/.
2. In WordPress, go to **Plugins > Add New > Upload Plugin** and select the ZIP.
3. Activate and follow steps 3–6 above.

== Frequently Asked Questions ==

= Do I need an API key or a separate AI account? =

No. Arcio's AI runs on our managed infrastructure and is included with every plan, including the free plan. There's nothing to set up beyond activating the plugin.

= How does the free plan work? =

The free plan gives you 10 analyses per calendar month with full access to all suggestion features. It's genuinely useful for small sites and a great way to evaluate Arcio before committing to a paid plan.

= What counts as one analysis? =

One analysis = running Arcio on one post or page. The analysis examines that post against your entire content library and produces suggested links. Indexing posts (the initial summary step) does not count toward your analysis quota.

= Are there site limits? =

No. You can install Arcio on as many WordPress sites as you want on any plan. Your monthly analysis quota is shared across all of them.

= Will Arcio change my posts automatically? =

No — and that's intentional. Arcio surfaces suggestions, but nothing changes in your content until you click **Apply**. You stay in full editorial control. If you do apply a link and want to undo it, every insertion uses WordPress revisions so you can roll back from the post editor.

= Is my content secure? =

Yes. Post content is sent to Arcio's managed AI service when you trigger an analysis, and a short excerpt (title plus roughly the first 300 words) is sent when a post is published or updated so its semantic embedding stays current. Content is processed in real time and is never permanently stored, logged, or sold. Authentication uses an HMAC signature derived from your Freemius install credentials — no plain credentials are ever transmitted.

= How quickly will I see SEO results? =

Internal linking improvements typically show up within 4–12 weeks as Googlebot recrawls and reweights your pages. Sites with larger archives generally see faster, more significant gains. Internal linking is a structural improvement that compounds over time, not a one-time quick fix.

= Does this plugin slow down my site? =

No. Arcio loads no scripts or styles on your site's frontend. All processing happens in the WordPress admin area, only when you trigger it.

= What happens if I deactivate the plugin? =

Links you applied to your post content remain in place — they're standard HTML links in your published content. Suggestion data and post indexes are retained in the database. If you uninstall the plugin entirely, its database tables are removed.

= Can I cancel my paid plan? =

Yes, anytime, from your Arcio account. Your plan stays active through the end of the current billing period.

== Screenshots ==

1. Arcio dashboard with post index, analysis controls, and link health overview.
2. Suggestions table showing AI-recommended internal links with anchor text, target post, and confidence score.
3. Settings page with analysis preferences and link insertion guardrails.

== Changelog ==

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

= 3.2.4 =
Required for semantic search: Google retired the old embedding model. After updating, Arcio rebuilds stored embeddings in the background. Also corrects plan and pricing messages.

= 3.1.2 =
Major change: Arcio now uses a managed AI service. The OpenRouter API key field has been removed — no third-party accounts or API keys are needed. Existing users will be migrated automatically and the new free plan grants 10 analyses per month.

= 1.6.0 =
Critical fix: suggestion action buttons (Approve, Reject, Apply, etc.) were completely non-functional in previous versions. Update recommended.

== External services ==

Arcio relies on external services to analyze content and suggest internal links.

**1. Arcio Managed AI Relay**
This plugin connects to the Arcio Managed AI Relay (hosted at `https://getarcio.com/?rest_route=/arcio-relay/v1/`) to proxy requests to the AI model securely without exposing an API key in the plugin code.
- **What is sent:** When you click "Analyze Content" or run bulk analysis, the post titles and body content are sent to this relay service. When a post or page is published or updated, its title and a short excerpt (roughly the first 300 words) are sent to generate a semantic embedding.
- **When is it sent:** Data is sent when you explicitly trigger an analysis, when a background analysis job you started runs, and when a post or page is published or updated (embedding refresh).
- **Privacy & Terms:**
  - [Terms of Service](https://getarcio.com/terms/)
  - [Privacy Policy](https://getarcio.com/privacy-policy/)

**2. Google Gemini API**
The Arcio Managed AI Relay forwards requests to the Google Gemini API (`generativelanguage.googleapis.com`) to generate embeddings and analyze text. The plugin itself never contacts Google directly — all AI traffic goes through the Arcio relay.
- **What is sent:** Post content and titles are forwarded by the relay to the Gemini API to understand semantic context and generate linking suggestions.
- **When is it sent:** Data is sent only when you trigger a post analysis, or when a post embedding is generated after a post is saved or analyzed.
- **Privacy & Terms:**
  - [Google Privacy Policy](https://policies.google.com/privacy)
  - [Google Terms of Service](https://policies.google.com/terms)
