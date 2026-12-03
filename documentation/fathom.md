# Fathom Analytics and AI referrals

Every kirby-base site uses Fathom Analytics. kirby-base provides:

- **the tracking script**, through the `base/fathom-analytics` snippet;
- **a monthly AI referral report**: how many people arrive from AI tools, from which tools, and
  on which pages. This is how we measure whether the [attribution](attribution.md) and
  [crawler](crawlers.md) work is getting BSBI credited.

## Setting up a site

### 1. Site ID in config (committed)

```php
// site/config/config.php
'fathom' => array_merge(
    ['siteId' => 'ABCDEFGH'],
    is_file(__DIR__ . '/fathom.php') ? require __DIR__ . '/fathom.php' : []
),
```

The site ID isn't secret: it appears in every page. Keep it in the committed config. That way
tracking can never be lost because a gitignored file is missing on a server.

The snippet reads the ID from config, so the site's header only needs:

```php
snippet('base/fathom-analytics');
```

Passing `['dataSite' => '…']` still works, and overrides the config.

### 2. API token in a gitignored file (only where reports are run)

```php
// site/config/fathom.php: add to .gitignore
return [
    'apiToken' => '…',
];
```

- **Create the token:** in Fathom, go to **Settings → API** (app.usefathom.com/api) → **Add new**.
  Give it **"Read some sites"** access to this site only. A leaked token can then read nothing
  else and change nothing. Fathom shows the token once.
- **Add the file on each server by hand.** Deploys come through git, so the file won't arrive
  with them, the same as `turnstile.php`. Commit a `fathom.example.php` with an empty token so
  the next person knows what's needed: copy [examples/fathom.example.php](examples/fathom.example.php).
- **Without the file,** the site works normally. Only the reports are unavailable.

## The Stats panel

Turn it on in the committed config:

```php
'fathom' => array_merge(
    ['siteId' => 'ABCDEFGH', 'showPanel' => true],
    is_file(__DIR__ . '/fathom.php') ? require __DIR__ . '/fathom.php' : []
),
```

A **Stats** entry then appears in the Panel's side menu, below Indexes. It is shown to admins
and editors by default; set `'panelRoles' => ['admin']` in the same array to change that.

To add a **See more on the Fathom dashboard** button to its header, put the dashboard's address
in the same array: `'dashboardUrl' => 'https://app.usefathom.com/…'`. It isn't secret, so it
belongs in the committed config. An address that isn't http(s) is ignored.

| Section | Shows |
|---|---|
| Visitors and page views | Today, this month and this year to date |
| Visits from AI tools | The current month so far and the three before it: all visits, visits from AI tools, their share, Fathom's own AI count, ChatGPT-tagged visits and search engine visits. Select a month to see it by tool and the pages AI visitors land on |
| AI crawlers | The crawler policy's decision for each audience and how many known bots it covers, with a link to robots.txt. Crawlers don't run Fathom's script; with Cloudflare configured, this card also shows what they fetched ([cloudflare.md](cloudflare.md)) |

Fathom figures are cached in the plugin's `fathom` cache. Current figures are kept for
30 minutes, and finished months indefinitely, because they no longer change. **Refresh**
re-fetches the current figures only. A first view costs 23 API requests; later views cost
none until the cache expires. Without a token, the panel says so and still shows the crawler
policy.

### Figures for each page

A **Stats** tab on a page shows that page's own visitors and page views: today, this month,
and this year's page views. (A year's visitors aren't shown: someone who visits in different
months would be counted more than once, and an exact figure would cost another request.) Each
language with its own content gets its own table under its own address, such as
`/plants/bluebells` and `/cy/planhigion/clychau-glas`. A language without its own content is
left out.

Add the tab to a page blueprint, or to a layout several blueprints extend:

```yaml
tabs:
  stats: tabs/page-stats
```

On a site whose blueprints already have many tabs, put the figures on the Info tab instead.
Kirby moves tabs that don't fit across the screen into a "…" menu, and tabs from a shared
layout come before a blueprint's own. `tabs/info-and-stats` is the Info tab with the figures
in a second column, fetched only when Info is opened:

```yaml
tabs:
  info: tabs/info-and-stats
```

- **Who sees it:** the same roles as the Stats area, and only when `showPanel` is on. Kirby
  can't hide a tab by role, so anyone else who opens the page sees the tab with a one-line note,
  and Fathom isn't asked.
- **When Fathom is asked:** the Panel fetches a section's data only when its tab is shown, so
  opening a page on another tab costs nothing. Opening the Stats tab costs three requests per
  language. The figures are then kept for 30 minutes per page and address; **Refresh** asks
  again.
- **Only the current address counts.** Visits recorded before a page was moved or renamed
  aren't included, and the tab says so.
- **Another host using the same site ID**, such as a staging copy, is counted too. To leave it
  out, set `'hostname'` in the `fathom` array to the site's hostname as Fathom records it. Check
  the form first, with or without `https://`, in Fathom's hostname report: a wrong value gives
  every page zero.

## Events

Record an outcome, such as a purchase, a booking or a sign-up, as a Fathom event. Fathom then
shows which pages and sources lead to it.

```php
use BSBI\WebBase\helpers\FathomEvent;
use BSBI\WebBase\helpers\FathomEventOnce;

if ($orderIsComplete && (new FathomEventOnce(kirby()->session()))->claim('order:' . $orderId)) {
    snippet('base/fathom-event', [
        'event'       => new FathomEvent('Shop purchase', FathomEvent::pence($total)),
        'removeQuery' => ['status'], // tidy the address bar
    ]);
}
```

- **Sent from the browser.** Fathom has no way to take events from the server, so an ad blocker
  that blocks Fathom blocks its events too. The script waits for Fathom's deferred script to
  load.
- **Once.** `FathomEventOnce` remembers in the visitor's session which outcomes have been sent,
  so a reload doesn't count one twice. Its keys stay on the server, so they may name an order.
- **Values are in pence**, in the currency set for the site in Fathom. `FathomEvent::pence()`
  converts. Leave the value out when a payment is in another currency, so it isn't counted as
  the wrong amount.
- **No personal data in names or values:** no order IDs, names or email addresses. Fathom shows
  the name as given and groups by it, so keep to a few fixed names.
- **`removeQuery`** takes the named query parameters out of the address bar, for example
  `?status=success`, so a bookmark or a shared link of the page doesn't look like a new outcome.
- **The snippet prints nothing** on a site without a Fathom `siteId`.

### Events in the Stats area

List the events to report in the `fathom` config, and the Stats area gains an **Outcomes**
card: each event's completions and value for the current month so far and the three before it,
the same months as the AI figures.

```php
'fathom' => [
    // …
    'events' => ['Shop purchase', 'Shop donation', 'Event booking'],
],
```

- **Cost:** one API request per event per month. Finished months are kept for good and the
  current month for 30 minutes, so after the first view it's one request per event each time
  the figures are refreshed.
- **An error** shows on the card alone, so the rest of the Stats area still shows.
- **A month with no events** shows 0. Fathom lists an event only once it has received one.
- **Fathom's event figures** are `conversions`, `unique_conversions` and `value`. The value is
  the total of the events' values, in pence.

## Running the AI referral report

From the site's root folder (the one holding `index.php` and `kirby/`):

```
php site/plugins/kirby-base/bin/fathom-ai-report.php 2026-09 2026-11
php site/plugins/kirby-base/bin/fathom-ai-report.php 2026-11 --csv >> ai-referrals.csv
```

Give one month, or a first and last month. `--csv` prints one row per figure
(`taken_on, month, measure, source, visits, total_visits`), ready to append to a tracker.

For each month it reports:

| Figure | What it is |
|---|---|
| Total visits | Every visit to the site that month, for context |
| AI tool domains | Visits referred by each domain in `AiReferralReport::DEFAULT_AI_DOMAINS`, including those with none |
| Fathom's AI classification | Fathom's own grouping of AI referrals (`ai_source`). Kept as a cross-check on the domain list |
| Tagged `utm_source=chatgpt.com` | ChatGPT adds this to its links, so it catches clicks that lost their referrer |
| Search engines | Google, Bing and DuckDuckGo, as a comparison point |
| Top pages from AI tools | The ten pages AI visitors land on most |

Each month takes five API requests. Requests count towards the Fathom account's monthly pageviews
and its rate limit (600 an hour on the included tier). Anything that runs often, such as a
future Panel dashboard, must cache the results. Past months never change, so they can be cached
indefinitely.

## The measurement process

Follow the same steps every time, so the numbers can be compared.

**Monthly, on the first working day,** for the month just ended:

1. Run the report with `--csv` for that month and append the rows to the tracker.
2. Glance at the readable report. If the domain list and Fathom's classification disagree
   sharply, find out why before trusting either.

**Quarterly: the question set.** Fathom shows clicks. The question set shows whether BSBI is
**named**, which matters more, because most people never click.

1. **Ask the same questions every time** (10–15). Never reword them. Mix ones that name BSBI with
   ones that don't ("How do I submit a plant record in Britain?").
2. **Use the same tools every time,** with web search on: ChatGPT, Claude, Perplexity, Gemini and
   Copilot.
3. **Use a clean session every time:** logged out, a private window, or a new chat with memory off.
4. **Record one row per question per tool:** date, tool and model, question, names BSBI?, links a
   BSBI site?, which URL, cites someone else instead?, accurate? Save the answer text or a
   screenshot.

**Baseline:** take both measurements before any change meant to improve credit goes live.
Otherwise there is nothing to compare against.

## What the figures can't show

- **Only human visits are counted.** Fathom's script runs in browsers. AI bots fetching pages
  never appear: they are governed by the crawler policy, and visible only in server logs.
- **AI figures are a floor.** Clicks from AI apps, and pasted links, often arrive with no
  referrer and count as Direct. Watch the trend rather than the absolute number.
- **Some AI traffic can't be separated out.** Google's AI Overviews arrive as google, and Copilot
  inside Bing as bing.

## Changing the tracked domains

Changing `DEFAULT_AI_DOMAINS` changes the trend. Add a domain only with a dated note here, so
later readers know when the series changed.

| Date | Change |
|---|---|
| 2026-12-02 | List started: chatgpt.com, chat.openai.com, perplexity.ai, claude.ai, gemini.google.com, copilot.microsoft.com, chat.mistral.ai, you.com, meta.ai |

## Code

The code lives in `classes/helpers/`: `FathomSettings` (the config), `FathomClient` (the API,
with an injectable HTTP function for tests), `AiReferralReport` (the monthly figures) and
`FathomApiException`. A month's figures come back as `models/AiReferralMonth`. The Stats panel is
`StatsPanel` (the Panel area, roles, refresh route), `StatsDashboard` (its data and caching) and
`SiteStatsReport` (visitors and page views, as `models/SiteStatsPeriod`), with the
`k-site-stats-view` component in `index.js`. To get the report for the current site, call
`AiReferralReport::forSite(kirby())`. Tests are in `tests/Unit/helpers/`.
