# Cloudflare crawler figures

The [crawler policy](crawlers.md) decides what robots.txt asks each kind of crawler. Fathom
([fathom.md](fathom.md)) counts the people who click through from AI answers. Neither shows what
the crawlers themselves do, because they don't run Fathom's script. Cloudflare sees every
request, so kirby-base reads it from Cloudflare's GraphQL Analytics API and shows it in the
Panel's **Stats** area, in the AI crawlers card.

## What it shows

For each month, by audience (the policy's audiences) and by crawler:

| Figure | What it is |
|---|---|
| Requests | Every request Cloudflare verified as that crawler, including blocked ones |
| Unverified | Requests using a known crawler's name that Cloudflare couldn't verify. Mostly scanners: in November 2026 most "Googlebot" requests to docs.bsbi.org were probes for `/.env` and similar files. Some genuine crawlers aren't on Cloudflare's verified list, so they appear only here |
| Fetched against robots.txt | Requests that reached the site although robots.txt asks that crawler not to fetch the page |
| Blocked by Cloudflare | Requests Cloudflare refused (HTTP 403) without passing them to the server |
| Refused by the server | Requests the web server itself refused (HTTP 403), such as a hosting company's firewall or bot protection. Highlighted when the audience is open, because then something nobody chose is overriding the policy |
| Pages fetched against robots.txt | The ten pages most fetched against robots.txt |
| Crawls per click-through | Each AI company's crawler requests against visitors from its AI tool (Fathom). The clearest measure of whether being open to AI earns visits |

"Fetched against robots.txt" is the figure to watch. robots.txt only binds crawlers that choose to
honour it; this shows how well they do, and so whether enforcing a block in Cloudflare is worth it.

## Setting up a site

### 1. Config (committed)

```php
// site/config/config.php
'cloudflare' => array_merge(
    [
        'zoneId'   => '…',                // the zone's overview page in Cloudflare; not secret
        'hostname' => 'docs.example.org', // optional: defaults to the site's own hostname
    ],
    is_file(__DIR__ . '/cloudflare.php') ? require __DIR__ . '/cloudflare.php' : []
),
```

A zone often covers several sites (bsbi.org covers every BSBI subdomain). `hostname` picks out
this site's requests.

### 2. API token in a gitignored file

```php
// site/config/cloudflare.php: add to .gitignore
return ['apiToken' => '…'];
```

Create it in Cloudflare: **My Profile → API Tokens → Create Token → Custom token**.

- **Permissions:** **Analytics & Logs → Analytics → Read** (search for "Analytics"). Tick
  nothing else: "Zone → Read" in *DNS & Zones* is zone management, not
  traffic figures, and account-level analytics isn't needed.
- **Zone resources:** your zone only.

A leaked token can then only read that zone's analytics. Commit a `cloudflare.example.php` with an empty token:
copy [examples/cloudflare.example.php](examples/cloudflare.example.php).

### 3. A daily cron job

Cloudflare keeps only about 31 days of history on the free plan, so each finished day is saved to
a JSON file in `site/logs/cloudflare/`. Run this daily from the site's root folder (the one holding
`index.php` and `kirby/`):

```
php site/plugins/kirby-base/bin/cloudflare-crawler-snapshot.php
```

It saves every finished day of the last 30 not yet saved (one API request each) and prints how
many. Each saved request records the status sent to the crawler, the server's own status (which tells a
refusal by Cloudflare from one by the server) and Cloudflare's verified-bot category. The Panel also saves up to five missing days when the Stats area is opened, at most once an
hour, but don't rely on that: a month nobody opens it is lost after 31 days.

The saved files keep the raw requests (user agent, path, status, count), not totals, so the
figures are recalculated when the bot list or robots.txt changes.

## What the figures can't show

- **Crawlers are recognised by name, then checked.** A request is matched to a crawler when its user
  agent contains a token from `CrawlerPolicy::KNOWN_BOTS` (the longest match wins), and counted
  only if Cloudflare's `verifiedBotCategory` confirms it (available on the free plan). Crawlers
  Cloudflare doesn't verify show only as unverified.
- **Crawlers disguised as browsers aren't counted at all.**
- **Robots.txt is judged as it is now,** not as it was on the day. After changing the policy, older
  days are judged by the new rules.
- **A busy day can be cut short.** Each day is one query of up to 5,000 rows (user agent × page ×
  status). A day that hits the limit is marked, and the Panel says how many.
- **Days are UTC.**

## The hosting company's protections

A refusal by the server usually means the hosting company's firewall or bot protection (on
Cloudways, the Security section: its "SplashScreen" bot challenge refuses crawlers that can't run
JavaScript). It applies to every application on that server, and it even refuses /robots.txt, so
a crawler it blocks can't read the site's rules. In December 2026 it was refusing ClaudeBot on
docs.bsbi.org while letting Claude-SearchBot through. Check this column after any change of
hosting or security settings.

## Cloudflare's own AI settings

Cloudflare's "AI Crawler and Agent access policies" (Security → Settings → Bot traffic) can block
Search, Training and Agents crawlers outright, but they apply to the whole zone. BSBI leaves them at
Allow deliberately, so each site's crawler policy decides per site, per audience and per page.
Changing them needs a decision for every site in the zone. These figures are the evidence for that
decision.

## Code

In `classes/helpers/`: `CloudflareSettings` (the config), `CloudflareClient` (the API, with an
injectable HTTP function for tests), `CrawlerTrafficReport` (daily snapshots and monthly figures),
`CrawlerDayStore` (the daily files), `RobotsTxtMatcher` (RFC 9309 matching against the served
robots.txt) and `CloudflareApiException`. A month comes back as `models/CrawlerTrafficMonth`.
`StatsDashboard` adds it to the Stats area. Tests are in `tests/Unit/helpers/`.
