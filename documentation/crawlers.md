# Crawlers, AI and robots.txt

kirby-base writes each site's `robots.txt` from a **crawler policy**. The policy is a set of
decisions about who may read the site automatically. You set it in config and, where needed,
page by page in the Panel. You don't edit `robots.txt` by hand.

This guide covers:

1. [The audiences](#the-audiences)
2. [What you get if you do nothing](#what-you-get-if-you-do-nothing)
3. [Setting your site's policy](#setting-your-sites-policy)
4. [Decisions on individual pages](#decisions-on-individual-pages)
5. [What robots.txt can and can't do](#what-robotstxt-can-and-cant-do)
6. [Checking and maintaining it](#checking-and-maintaining-it)
7. [Upgrading from the old robots.txt](#upgrading-from-the-old-robotstxt)

## The audiences

Every known bot belongs to one audience. The first three match the audiences used for access
decisions in the digital strategy, so a decision made there can be copied straight into config.

| Config key     | Audience                     | What it means                                                                   | Example bots                                          |
|----------------|------------------------------|---------------------------------------------------------------------------------|-------------------------------------------------------|
| `everyone`     | Everyone (search engines)    | People finding pages through search                                             | Googlebot, Bingbot, Applebot, DuckDuckBot              |
| `ai-answering` | AI answering a question      | A person asks an AI tool something; it looks the page up and **links back to it** | OAI-SearchBot, ChatGPT-User, Claude-SearchBot, Claude-User, PerplexityBot |
| `ai-training`  | AI training                  | Content collected to train a model, **with no link back**                      | GPTBot, ClaudeBot, Google-Extended, Applebot-Extended, CCBot |
| `seo-tools`    | SEO and marketing tools      | Commercial SEO, advertising and marketing-intelligence crawlers                | AdsBot-Google, DataForSeoBot, SemrushBot-SWA           |
| `scrapers`     | Scrapers and dataset builders | General scrapers and dataset tools                                             | Scrapy, img2dataset, Diffbot, GoogleOther              |

The full list is `CrawlerPolicy::KNOWN_BOTS`.

**"AI answering a question" is the audience that credits you.** These bots fetch a page when
someone asks about it, and the answer cites and links to the page. Closing it means AI answers
about your subject come from other people's copies of your material, with no link back to you.

**"AI training" earns no credit.** Closing it stops new collection. It doesn't remove anything
a model has already learned.

Each audience gets one of three decisions:

- `open`: may read the site.
- `closed`: may not.
- `undecided`: the strategy's "To decide". It is recorded as undecided, and until someone
  decides it behaves as the site's `undecided` setting, which is `closed` unless you change it.
  This lets you write down that a decision is still open without accidentally opening anything.

Two rules hold whatever the config says:

- **No audience is more open than Everyone.** If `everyone` is closed (for example on a
  staging site), every crawler is closed.
- **Pages that need a login or password are closed to every crawler,** together with their
  files and every page below them. That covers `requiredRoles` (while it is in force),
  the page `password` field and `templatePasswords`. A whole-site `requiredRoles` closes the
  whole site. By default each such page is listed by path; `'listRestrictedPages' => false`
  leaves them out (see [Keeping login pages' addresses private](#keeping-login-pages-addresses-private)).

## What you get if you do nothing

Without a `crawlers` option you get almost the same robots.txt as before the policy became
configurable:

- Everyone: **open**.
- Every other audience: **closed**.
- Closed to every crawler: `/kirby/`, `/panel/`, `/site/`, `/content/`, `/media/`, and the
  search and login pages. Each of those two is closed three ways: the page itself
  (`/search$`), with a query (`/search?`) and anything below it (`/search/`). `/search/`
  alone, as the old file had it, left `/search` and `/search?q=…` open. A bare `/search`
  would also close any page whose path starts with the word, such as `/searching-for-…`.

The differences from the old file are listed in
[Upgrading from the old robots.txt](#upgrading-from-the-old-robotstxt). They are corrections:
some bots were filed under the wrong audience, and some lines in the old file did nothing.

## Setting your site's policy

Add a `crawlers` option to `site/config/config.php`. Every key is optional. Leave a key out
and you get the default.

```php
'crawlers' => [
    // open | closed | undecided, per audience
    'audiences' => [
        'everyone'     => 'open',
        'ai-answering' => 'open',
        'ai-training'  => 'undecided',
        'seo-tools'    => 'closed',
        'scrapers'     => 'closed',
    ],

    // How 'undecided' behaves until a decision is made: 'open' or 'closed'
    'undecided' => 'closed',

    // Paths closed to every crawler. Setting this REPLACES the default list, so
    // copy in any defaults you still want.
    'disallowPaths' => [
        '/kirby/', '/panel/', '/site/', '/content/',
        '/search$', '/search?', '/search/', '/login$', '/login?', '/login/',
    ],

    // Paths closed to every crawler IN ADDITION to disallowPaths
    'protectedPaths' => ['/downloads/licensed/'],

    // Add a bot the built-in list doesn't know yet, or move a bot to another audience
    'bots' => [
        'NewAiBot'  => 'ai-training',
        'Amazonbot' => 'ai-answering',
    ],

    // Close (or open) one bot regardless of its audience.
    // 'open' means it gets the same rules as search engines.
    'botAccess' => [
        'Bytespider' => 'closed',
    ],

    // Add a Content-Signal line stating the site's defaults (on by default)
    'contentSignal' => true,

    // How long the built robots.txt is kept, in minutes (default 60; 0 builds it
    // on every request). See "Checking and maintaining it".
    'cacheMinutes' => 60,

    // List pages that need a login or password as closed (default true). false
    // leaves them out, so their addresses aren't published in robots.txt.
    'listRestrictedPages' => true,
],
```

### Keeping login pages' addresses private

robots.txt is public, so listing each page that needs a login also publishes its address
(for example `/about/governance/finance-committee-meeting-sep-2026`). It doesn't protect
the page: the login does that, and a crawler asking for it gets the login or password form
instead of the content.

`'listRestrictedPages' => false` leaves those pages out. They are still never given an
`Allow` line, even under a page whose AI access is open. Two things to know first:

- **Keep `/media/` closed** (it is in the defaults). Each listed page also closes its files
  folder under `/media/pages/…`; without the listing, only a closed `/media/` keeps crawlers
  off a restricted page's files if they are linked from somewhere public. Neither stops a
  person with the address: Kirby's media files aren't behind the login.
- Crawlers that try a restricted page get the login or password form, and the Stats area
  counts them as normal requests, not as "against robots.txt".

The config is checked strictly. An unknown audience, a mistyped decision, or a bot name with
a space in it all raise an error. That error is logged and emailed, and robots.txt falls back
to the kirby-base defaults rather than failing. A broken robots.txt can stop search engines
crawling the whole site, so the fallback is deliberate.

### Recommended starting points

These are starting points to adapt, not rules.

**A public information site that wants to be found and credited** (e.g. bsbi-docs):

```php
'crawlers' => [
    'audiences' => ['ai-answering' => 'open', 'ai-training' => 'undecided'],
    'disallowPaths' => [
        '/kirby/', '/panel/', '/site/', '/content/',
        '/search$', '/search?', '/search/', '/login$', '/login?', '/login/',
    ],
],
```

This removes `/media/` from the closed list. Images and PDFs on public pages can then appear
in search and AI answers, while files on restricted pages stay closed (see the restricted-pages
rule above), unless `listRestrictedPages` is false.

**A site that sells or licenses its content:** leave `ai-answering` open for the public
"front door" pages, close `ai-training`, and close the paid sections either with
`requiredRoles` (best) or page by page.

**A staging or test site:** `'audiences' => ['everyone' => 'closed']`.

### Content-Signal

When `contentSignal` is on, the `*` group carries a line such as:

```
Content-Signal: search=yes, ai-input=yes, ai-train=no
```

This is a newer, machine-readable way of stating the same policy. Not every crawler reads it,
but it costs nothing. An `undecided` audience is left out of the line, which the convention
reads as "no preference stated".

## Decisions on individual pages

Add the **AI access** tab to any page blueprint that needs it:

```yaml
tabs:
  aiAccess: tabs/ai-access
```

On a site whose blueprints already have many tabs, use `permissions: tabs/permissions-and-ai-access`
instead. It's the Permissions tab with AI access in a second column, so there's no extra tab to
push a blueprint's own tabs into the Panel's "…" menu.

The tab has two fields, **AI answering a question** (`aiAnswering`) and **AI training**
(`aiTraining`). Each can be set to *Same as the page above*, *Allowed* or *Not allowed*.
These show as `open` and `closed` in the stored content and config. *To decide* is only for a
site's config, where the Stats area lists it as a decision still to make. On a page it would be
a third way of saying *Not allowed*. A page saved with `undecided` before 3.83.1 is still read
as before.

The tab says *Not allowed*, not *Blocked*, on purpose: robots.txt asks crawlers to stay away
but can't stop one that ignores it. The Stats area keeps *blocked* for what Cloudflare actually
refuses.

- A decision applies to the page, its files and every page below it, unless a page below
  sets its own decision.
- A page can be **opened** under a closed site or a closed parent, or **closed** under an open
  one. For example, close AI training for the whole site but open it for the "Getting started"
  section.
- Pages that need a login or password stay closed whatever the tab says.

Only pages whose decision differs from what robots.txt would already give them get a rule, so
the file stays short.

## What robots.txt can and can't do

robots.txt is a **request**, not a lock. The large AI operators (OpenAI, Anthropic, Google,
Apple, Perplexity, Meta) say they honour it, but some crawlers ignore it.

- **To protect content, restrict access to it.** Use `requiredRoles`, a page password or
  `templatePasswords`. A protected page returns a login or password form instead of the
  content, whoever is asking. The crawler policy then also lists the page as closed in
  robots.txt (unless `listRestrictedPages` is false), but that is a courtesy, not the
  protection.
- **To stop crawlers that ignore robots.txt,** block or rate-limit them on the server or at
  the CDN (for example Cloudflare's bot controls). That isn't something kirby-base can do, but
  it can show how often it happens: see [Cloudflare crawler figures](cloudflare.md).
- **Some changes don't take effect at once.** Crawlers keep a copy of robots.txt, often for up
  to a day, so changes aren't instant. And anything a model has already been trained on stays
  in it.

## Checking and maintaining it

- Visit `/robots.txt` on the site. Each group starts with a comment naming its audience and
  whether it is open or closed, so you can read it against your policy.
- **robots.txt is kept, not rebuilt on every request.** Building it reads every page of the
  site, which on a large site takes seconds. The built file is kept for `cacheMinutes` (default
  60), one copy per language, in the plugin's `robots` cache. Changes that can alter it drop it
  at once, so a new password, role restriction or AI access decision shows on the next request:
  a page added, removed, moved, renamed, published or unpublished, or given another template; an
  edit to a page's password, roles or AI access; or a site change. Ordinary edits and page views
  keep it. (Before 3.85.1 every page view dropped it, because Kirby fires `page.render:after`
  on each one, so robots.txt and the Stats area were rebuilt on nearly every request.) A change to the `crawlers` config or a new kirby-base version also shows
  on the next request (since 3.81.3), because each copy is kept under both. Requests from the command line (the daily Cloudflare snapshot) keep their
  own copy.
- Paths are the page URLs in the site's **current language** only. On multilingual sites,
  check the other languages' URLs and add them to `protectedPaths` if needed.
- **New bots appear regularly.** Add them in the site's `bots` config straight away, then
  raise them for `CrawlerPolicy::KNOWN_BOTS` so other sites get them too. Review the list
  whenever the policy is reviewed.
- The code lives in `classes/helpers/`: `CrawlerAudience` and `AccessDecision` are the
  vocabulary, `CrawlerPolicy` reads the config, `CrawlerPageScanner` reads the pages and
  `RobotsTxtBuilder` writes the file. Each has unit tests in `tests/Unit/helpers/`.

## Upgrading from the old robots.txt

If your site has no `crawlers` option, the output stays close to the old hardcoded file. These
are the differences:

- **Applebot and PetalBot** are now treated as search engines (Everyone) and no longer
  blocked. Applebot is Apple's ordinary search crawler (Siri, Spotlight, Safari suggestions).
  Apple's AI-training opt-out is the separate `Applebot-Extended` token, which is still closed.
- **New bots added:** Claude-SearchBot, Claude-User, Perplexity-User and MistralAI-User.
- **Removed:** `ChatGPT`, which isn't a real crawler name, and three names containing spaces
  (`Brightbot 1.0`, `Kangaroo Bot`, `Sidetrade indexer bot`), which robots.txt can't match.
  `Brightbot` is kept, without the version number.
- **Bots that share a decision now share a group**, with a comment naming the audience.
- **Pages needing a login or password** are now closed in robots.txt automatically.
- **The `Sitemap:` line** now comes at the end of the file.
- **The search and login pages** are closed with and without a query or trailing slash
  (since 3.81.3). The old `/search/` rule left `/search` and `/search?q=…` open. If your
  config sets `disallowPaths`, replace `'/search/', '/login/'` with the six entries in the
  example above.

A `robots-txt-additional` snippet still works: its lines go into the `*` group. For new rules,
use `protectedPaths` instead. Rules added through the snippet don't reach bots that have a
group of their own.
