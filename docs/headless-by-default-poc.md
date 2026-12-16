# Headless by default: optional themes POC

A fresh single-site installation starts with empty `template` and `stylesheet` options. The dashboard, post editor, REST API, feeds, XML-RPC, login, and cron still use their normal entry points. Appearance → Themes can activate an installed theme or deactivate the current one. Deactivation does not delete the theme or its settings.

## Design decisions

- `WP_HEADLESS_BY_DEFAULT` defaults to `true`. Define it as `false` in `wp-config.php` **before installation** to keep the themed installer default. This leaves `WP_DEFAULT_THEME` available as a recovery target for broken themes and does not modify existing options on upgrade. The standard PHPUnit bootstrap still installs its fixture theme.
- `wp_has_active_theme()` checks for an installed theme. Validation distinguishes an intentional empty pair (valid) from a configured theme with missing files (eligible for normal fallback). Theme path helpers return an empty string when unset; check the result before appending a filename. Core's theme-compat templates remain available, including embeds. `wp_get_theme()` still returns a `WP_Theme` object, but `exists()` is false and `errors()` reports `theme_no_active`.
- On public requests, `wp_using_themes()` defaults to false without a theme. The loader still runs `template_redirect` so canonical redirects, REST discovery, and sitemaps work. Feeds, robots.txt, favicon, trackbacks, and the core embed template bypass the fallback. For ordinary requests without a frontend, the fallback responds with 200 for the front page and 404 elsewhere, with a REST discovery link and `X-Robots-Tag: noindex`. `wp_headless_response` can replace the `status`, `headers`, or `body`. HEAD requests get the fallback headers without the body.
- Plugins can opt in per request through `wp_has_frontend` and supply a template through `template_include`; registering `template_include` alone does not opt in. The existing `wp_using_themes` filter still has the last word. If the provider does not supply a usable template, the headless fallback still runs.
- The Themes screen uses a capability-checked, nonce-protected POST to call `switch_theme( '' )`. Theme-specific menu entries are hidden without an active theme. The post editor uses core global styles, and the active themes REST collection is empty.

## Try it locally

1. Build the development assets with the standard `wordpress-develop` setup, configure an empty local database, and run the browser installer. Do not set `WP_HEADLESS_BY_DEFAULT` to `false` for this trial.
2. Visit `/` and a published post URL. Look for “This site has no frontend.” and the REST discovery and robots headers. Check the REST API, RSS feed, sitemap, and a post's embed URL separately.
3. Log in, open the dashboard, and edit a post in the block editor. Under Appearance → Themes, activate a theme and revisit `/`. Use **Deactivate theme** to go back to the headless response.
4. To try a plugin frontend, put the following code in an active plugin and add a `frontend.php` next to it that prints a page. With no theme, normal frontend requests now include that file.

```php
add_filter( 'wp_has_frontend', '__return_true' );
add_filter( 'template_include', static function ( $template ) {
	return ! wp_has_active_theme() && ! is_embed() ? __DIR__ . '/frontend.php' : $template;
} );
```

## Known gaps and scope

- **Multisite:** the installer keeps the previous default for multisite. Network theme policy, new-site provisioning, and `switch_to_blog()` interactions are not covered by this POC.
- **Child themes:** normal parent lookup and activation are retained; switching to headless and back with complex child-theme widget and menu mappings has not been audited exhaustively.
- **Customizer:** ordinary theme-dependent menu entries are hidden, but explicit theme previews and existing changesets have not been exhaustively tested. Direct access to every legacy appearance screen is not redesigned.
- **Upgrades and plugins:** no migration converts a themed site to headless. Rolling back to a core version that requires a theme should be done after reactivating a theme. Plugins that assume an active theme or concatenate theme paths without checking them will need to adopt the empty-state contract.
