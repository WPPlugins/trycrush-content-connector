=== TryCrush Content Connector ===
Contributors: trycrush
Tags: seo, blog, content marketing, redirects, llms.txt
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects your site to Crush (trycrush.ai): approved articles arrive as drafts and go live on their day, and approved SEO fixes are written for you.

== Description ==

Crush is an AI marketing assistant for small businesses. Its SEO/GEO channel helps your business get found on Google and named by AI assistants. This plugin is how Crush works on a WordPress site.

**What it does**

* Saves the articles approved in Crush as drafts, then publishes them on their day. With Ask me first (the default) nothing goes public before you approve it in Crush.
* Makes each article Crush wrote look at home in your theme: one small stylesheet for its key points, contents list and product cards (loaded on those posts only, in your theme's own fonts and colours), its cover picture above the text when your theme shows no featured image, and your business name as the author when the WordPress user Crush posts as shows under a login name such as "shop_manager". Your users are never changed.
* Fills in the title, description and focus keyword of each article in the SEO plugin you already use (Yoast SEO, Rank Math, All in One SEO or SEOPress). With no SEO plugin, it prints the article's meta description, its social sharing tags (Open Graph and Twitter, with the cover) and its structured data (schema.org BlogPosting and BreadcrumbList) itself, so the article is not left without them.
* Adds the questions and answers of each article Crush wrote to that article's page head as FAQ structured data (schema.org FAQPage), the format search engines and AI assistants read, unless your SEO plugin already prints one for that post.
* Keeps the pictures of each article in your own media library: the cover and the pictures inside the text are copied there once, with their alt text, so they load from your site (in the sizes WordPress makes for phones) and count for your domain in image search.
* Files each article in the category of your site that fits it, never in "Uncategorized", and gives it an address made from its title when the first one is taken (never "-2").
* Writes the SEO fixes approved in Crush: Google titles and meta descriptions in the SEO plugin you already use (Yoast SEO, Rank Math, All in One SEO or SEOPress) and image alt text.
* Shows the redirects for moved pages and the llms.txt Crush suggests on its settings page, where an administrator applies or dismisses each one. Nothing of the kind goes live without that click.
* Works on sites that block incoming requests (Cloudflare bot checks, firewalls, security plugins): the plugin collects Crush's work over an outbound connection every few minutes instead.
* Serves your site's IndexNow key file, so search engines accept Crush's "this page changed" notices for your site.
* Serves /llms.txt, a short plain-text summary for AI tools, only once an administrator applies one here or turns it on.
* Gives Crush a read-only list of your published posts, pages and WooCommerce products, so it can propose title, description and picture fixes for them.

**What it never does**

* It never edits your theme, never changes your users and never deletes your posts. On your public pages it only touches the articles Crush wrote: their styles, cover, author name and head tags, as listed above. Your own posts and pages stay exactly as they are.
* It never prints a tag twice: with an SEO plugin active, that plugin prints the description, the social tags and the structured data, and this plugin only fills in its fields.
* Articles go out exactly as approved in Crush, with their links. Through Crush's link sharing, on by default, some articles link to another business in your language: each link shows in Crush with Remove, and link sharing turns off in Crush's Settings.
* It never runs code sent from anywhere: Crush sends text and field values only.
* On this plugin's own routes it works with content permissions only (posts, pages, products, media, categories) whenever it acts for Crush, through a signed request or Crush's login, even when the connected user is an administrator: never your settings, users, plugins or themes.
* A redirect goes live only when an administrator applies it on the settings page and no redirect plugin runs, and it only answers an address that would otherwise be a "page not found".

Every change Crush makes shows in Crush with Undo.

This plugin needs a Crush account (https://trycrush.ai). Crush is a paid service: you need a Crush plan to use this plugin. Many sites can connect to Crush without it, through WordPress's built-in "approve this connection" screen; Crush asks you to install this plugin when your SEO plugin needs it (Yoast SEO keeps its fields read-only to other apps) or when your site blocks incoming requests.

== Installation ==

1. In WordPress, open Plugins, then Add New Plugin, search for TryCrush Content Connector, click Install Now, then Activate.
2. In Crush, open SEO/GEO and choose Connect WordPress. If WordPress's approve screen opens, approve it and you are done.
3. Otherwise copy the connection code Crush shows. In WordPress, open Settings > TryCrush Content Connector, paste the code and click Connect.

The code works for 15 minutes. If you connected through WordPress's own approve screen first, Crush pairs the plugin by itself. If you disconnect the site in Crush, the plugin forgets the connection and shows the code field again.

== Frequently Asked Questions ==

= Does Crush publish without my approval? =

Not unless you choose Hands-off in Crush. With Ask me first (the default) every article waits in Crush for your approval, is saved here as a draft, and only goes live on its day.

= What happens when I disconnect or uninstall? =

Disconnect (Settings > TryCrush Content Connector) stops all work and makes Crush forget this site. Uninstalling also removes the plugin's settings, its redirect table and its own fields on posts, unless another copy of the plugin is installed and still uses them. Articles already published stay: they are your content.

= My site is behind Cloudflare or a firewall. =

That is fine. When Crush cannot reach the site, the plugin collects the work itself every few minutes over an outbound connection. WP-Cron runs on visits, so a site with very few visitors may take longer; a real server cron that loads wp-cron.php keeps it prompt.

= Does it slow my site down? =

No. On your public pages it serves two tiny plain-text files (the IndexNow key and, once it is on, llms.txt) and looks up pages that would otherwise be "not found". On the articles Crush wrote, and only there, it adds one small stylesheet (about 8 KB, from your own site, no fonts, no scripts) and a few lines in the page head.

= The author of Crush's articles shows as my business, not as my user. Why? =

Only when the WordPress user Crush posts as has a login or a role as its display name ("shop_manager", "admin"). Readers and search engines then see your business name instead. Give that user a real display name (Users > Profile > Display name publicly as) and the articles show it. No user is ever changed by the plugin.

= My theme already shows the featured image. Will the cover show twice? =

No. The plugin prints the cover above an article only when your theme printed no featured image for it. A developer can switch this off with the `crush_connector_print_cover` filter, and the head tags with `crush_connector_print_head`.

== External services ==

This plugin connects to Crush (https://trycrush.ai), a service by Crush, to do the work you ask Crush to do on this site. Its requests go to https://trycrush.ai/api/core/api. It talks to Crush only after you connect it (by pasting a code from your Crush account, or when Crush pairs it with your approval through WordPress's Application Passwords screen).

**What is sent to Crush, and when**

* When you click Connect: the connection code, this site's address, its REST API address, and the WordPress and plugin versions.
* About once a day, after each connection check, and when you change the llms.txt switch: the plugin version and what it can do, WordPress and PHP versions, which SEO plugin and which redirect plugin are active, whether llms.txt is on, whether the IndexNow key is set, whether pretty permalinks and WP-Cron are on, the site and REST API addresses, the site's name, the name of the active theme, and the names, slugs and post counts of your post categories with the default one (so each article is filed in the category that fits).
* Every few minutes while Crush reaches the site through the plugin (otherwise about once an hour): a signed request asking for work, then, for each piece of work, its result: post ids, statuses, addresses and slugs of posts Crush wrote; the SEO title and description of a page Crush is fixing; an image's alt text; a redirect's source and target; the llms.txt text.
* About once a week, and soon after you connect: a list of your published posts, pages and WooCommerce products, each with its id, address, title, slug and last change date, its SEO title and description, and the id, address and alt text of its featured image (and a product's gallery pictures). Drafts and private posts are never listed.
* When you click Disconnect: a signed notice that the site disconnected.

**What comes from Crush**

The articles and field values approved in Crush (title, content, excerpt, slug and alternative slugs, tags, category, cover image address, SEO title, description and focus keyword, the name shown as the author, the article's language, its questions and answers, alt text, redirects, llms.txt text) and the site's IndexNow key. Cover images and the pictures inside an article are downloaded into your media library only from Crush's image storage on DigitalOcean Spaces (digitaloceanspaces.com); a cover may also come from this site itself, when it is one of your own product photos. A picture on any other site is never downloaded. DigitalOcean terms: https://www.digitalocean.com/legal/terms-of-service-agreement and privacy policy: https://www.digitalocean.com/legal/privacy-policy

Every request is signed with a secret only this site and Crush know, and the plugin acts only on answers Crush signed. The one exception: when Crush answers that you disconnected the site in Crush, the plugin forgets its connection.

* Crush terms of service: https://trycrush.ai/terms
* Crush privacy policy: https://trycrush.ai/privacy

== Privacy ==

The plugin stores its pairing (a key id and a secret), the latest connection status, the llms.txt switch and text, the IndexNow key and a small redirect table in your WordPress database, and a few fields on the posts Crush wrote (the article's id, its questions and answers, the author name shown, its language). It sends no information about your visitors to Crush or anyone else, and sets no cookies.

== Changelog ==

= 1.3.0 =
* New name: TryCrush Content Connector (was Crush Connector), to tell it apart from other products named Crush.
* Crush works with content permissions only while it acts for the user who connected it, whatever that user's role.
* Redirects and llms.txt from Crush wait on the settings page until an administrator applies them.

= 1.2.0 =
* Articles Crush wrote look at home in your theme (one small stylesheet, on those posts only), show their cover, and keep their pictures in your media library.
* With no SEO plugin, each article gets its meta description, social tags and structured data; with one, nothing is printed twice.
* Security: pictures download only from Crush's own picture storage or this site, over https, never through a redirect, never over 10 MB.

= 1.1.1 and earlier =
* Article pictures in your media library, SEO fields for four SEO plugins, signed requests only, outbound pull mode, IndexNow key file. Full history: https://trycrush.ai

== Upgrade Notice ==

= 1.3.0 =
New name, content-only permissions for Crush, and redirects and llms.txt that wait for an administrator's click.
