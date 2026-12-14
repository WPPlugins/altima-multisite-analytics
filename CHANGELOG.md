# Changelog — Altima Multisite Analytics

## 1.5.1

- Google reports now go through the WordPress HTTP API, so the site's proxy settings and HTTP filters apply
- A browser request shares one time budget across all reports; slow properties show the saved numbers and refresh in the background

## 1.5.0

- New site portal: dark site header with live visitors, side navigation and clickable number tiles with trend lines that pick what the chart shows
- New Locations section: world map and US state map shaded by visitors or sessions, with country, state and city tables
- New Devices and tech section: device and new-vs-returning donuts, browsers and operating systems
- New When they visit section: day-by-hour heatmap with busiest day, busiest time and weekend share
- Traffic sources section with channel donut, channel performance, sources and referring websites
- Tables now show each row's share with a bar
- All-sites overview adds a combined visitors trend chart
- Maps are drawn locally; nothing is loaded from other sites

## 1.4.0

- Renamed to Altima Multisite Analytics (new slug altima-multisite-analytics); settings, site list and Google connection carry over automatically from MultiSite Analytics
- All functions, options and handles now use the altmsa prefix
- Added nonce checks to the Google sign-in return steps
- Site icons are now drawn locally instead of being fetched from Google
- Menu no longer claims a fixed position near the top of the admin menu
- The sign-in relay and uptime monitor moved out of this plugin into a separate service plugin

## 1.3.7

- At most 4 report requests to Google at a time per site, well inside Google's per-property limit shared with Site Kit and other tools

## 1.3.6

- Slow Google Analytics properties no longer show timeout errors: the dashboard shows the last saved report straight away and fetches a fresh one in the background, where it can wait up to 3 minutes
- Saved reports are kept when the plugin is updated

## 1.3.5

- Fixed: busy Google Analytics properties no longer fail with 'cURL error 28: Operation timed out'. Reports for a site are now requested from Google all at once instead of one batch, and the plugin waits up to 60 seconds

## 1.3.4

- Fixed: the printable client report no longer starts with a blank page
- Client report emails: engagement changes are shown in percentage points

## 1.3.3

- Readme: screenshots, a shorter summary and updated tags for the WordPress.org directory

## 1.3.2

- Client reports: a site with no Google Analytics visits in the period is not emailed to the client; the preview explains why and the log records it
- Client reports: '1 time' instead of '1 times'

## 1.3.1

- Client reports: chart dates now follow the site's timezone
- Client reports: web addresses with accents or non-English letters are shown readably
- Client reports: a figure that is zero in both periods shows 'no change'

## 1.3.0

- (no notes supplied)

## 1.2.4

- (no notes supplied)

## 1.2.3

- Sign in with Google now uses a dedicated Altima Web sign-in service (connect.altimaweb.com), with automatic fallback to a backup if it cannot be reached
- Clearer message when the sign-in service is unavailable; saved numbers keep showing

## 1.2.2

- Admin scripts now load from a file instead of inline
- Settings and Sites input sanitised on arrival
- Tested with WordPress 7.1 and PHP 8.5
- Passes the WordPress.org Plugin Check

## 1.2.1

- Fixed: speed tests now authenticate with the site's Google connection (Google no longer allows anonymous PageSpeed tests)
- Fixed: Google errors are no longer hidden behind Cloudflare 'Bad gateway' pages

## 1.2.0

- Search Console: clicks, impressions, CTR, position, top queries and pages, auto-matched per site, plus search insights
- PageSpeed Insights and Core Web Vitals per site (mobile and desktop) with the biggest fixes
- More Analytics: page titles, landing pages, events, new vs returning, cities
- Site view redesigned with tabs; custom date ranges; site icons; Search clicks in the all-sites table
- WP Dashboard widget and front-end admin-bar page stats
- Printable client report
- Optional PageSpeed API key setting

## 1.1.4

- Fixed: 'No data recorded' alarm no longer fires on low-traffic sites where quiet days are normal
- Sites with under 50 sessions now show 'Low traffic' instead of an unreliable health score

## 1.1.3

- Fixed: Sign in with Google could fail with 'The sign-in expired or was started somewhere else' when the button was triggered twice (prefetch, double-click, second tab) or the host's cache dropped temporary data. Each sign-in is now stored separately for up to an hour

## 1.1.2

- Connection service: the Google app ID and secret can now be saved in Analytics -> Settings on altimaweb.com, no wp-config.php edit needed

## 1.1.1

- Sign in with Google now checks the sign-in service first and shows a clear message if it is unavailable, instead of a raw error page
- Connection service has a status address for setup checks

## 1.1.0

- One-click Sign in with Google: no Google Cloud setup or keys for users
- Built-in connection service, switched on for altimaweb.com with two wp-config lines
- Simpler Settings screen; service account and own-app options moved under Advanced
- Fixed: a cancelled Google sign-in now says so instead of showing a generic error
- External services section added to the readme

## 1.0.0 — 2026-11-09

First release.

- One dashboard for every GA4 property: portfolio overview with totals, per-site table, sparklines, health scores and a "Needs attention" / "Wins" feed.
- Site switcher with previous/next, bookmarkable views, 7/28/90/365-day ranges, compare with previous period or last year.
- Per-site view: KPI tiles, trend chart vs comparison period, channels, devices, countries, top pages, top sources, realtime visitors.
- Insights engine: tracking gaps, traffic and engagement changes, key-event and conversion-rate drops, revenue, organic search loss, page winners/losers, mobile engagement gap, bot referrals, channel concentration, traffic spikes.
- Connect with a service account (recommended) or Google sign-in (OAuth). Secrets stored encrypted.
- Sites screen: choose properties, rename, group by client, set website URL.
- Per-user pin and hide. Role-based access to the dashboard.
- Weekly email digest, worst sites first. CSV export.
- Demo mode with six sample sites.
