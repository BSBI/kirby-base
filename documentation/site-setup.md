# Setting up crawlers, attribution and stats on a site

A checklist for turning on kirby-base's crawler policy, attribution, Fathom and Cloudflare
features on a site. Each feature is off until its config is set, so a site can adopt them one at
a time, in any order. Each step links to the full guide.

## Before you start

- [ ] **Update kirby-base** to 3.81.0 or later.
- [ ] **Decide the site's crawler policy.** For each audience (search engines, AI answering a
      question, AI training, SEO tools, scrapers): open, closed or undecided. This is a decision
      for the site's owners, not a technical one. Sites with members-only content need particular
      care: pages needing a login or password are closed to every crawler automatically, but
      check what else should be.

## 1. Crawler policy (robots.txt)

Guide: [crawlers.md](crawlers.md)

- [ ] Add the `crawlers` option to `site/config/config.php`:

```php
'crawlers' => [
    'audiences' => [
        'everyone'     => 'open',
        'ai-answering' => 'open',
        'ai-training'  => 'undecided',
        'seo-tools'    => 'closed',
        'scrapers'     => 'closed',
    ],
    'undecided' => 'closed',
    // The defaults include /media/; leave it out so images and PDFs on public pages
    // can be found (files of restricted pages are still closed automatically)
    'disallowPaths' => [
        '/kirby/', '/panel/', '/site/', '/content/',
        '/search$', '/search?', '/search/', '/login$', '/login?', '/login/',
    ],
],
```

- [ ] If the site has a `robots-txt-additional` snippet, move its rules into `protectedPaths`
      (snippet lines only reach the `*` group).
- [ ] Add the "AI access" tab to page blueprints where editors may need to override the policy
      for a page: `aiAccess: tabs/ai-access`.
- [ ] **Check:** visit `/robots.txt`. Each group starts with a comment naming its audience and
      decision. If the site is behind Cloudflare, the old file may be cached for a few hours:
      purge `/robots.txt` or wait.

## 2. Attribution (canonical links and structured data)

Guide: [attribution.md](attribution.md)

- [ ] Add the `publisher` option. On BSBI sites, copy bsbi-docs's block: the `id`
      (`https://bsbi.org/#organization`) must be identical on every site, so search engines treat
      them as one publisher.
- [ ] Add the `structuredData` option, mapping the site's templates to schema.org types
      (`'default' => 'WebPage'` covers the rest).
- [ ] If the site shows the same content at a second URL, mark the copy `noindex, follow`.
- [ ] **Check:** paste a page URL into the [schema.org validator](https://validator.schema.org/).

## 3. Fathom: tracking, AI referrals and the Stats panel

Guide: [fathom.md](fathom.md)

- [ ] Add the `fathom` option, with the site ID and the Stats panel:

```php
'fathom' => array_merge(
    [
        'siteId'       => 'ABCDEFGH',        // Fathom → site settings; not secret
        'showPanel'    => true,              // the Stats area, below Indexes
        'dashboardUrl' => 'https://app.usefathom.com/',
    ],
    is_file(__DIR__ . '/fathom.php') ? require __DIR__ . '/fathom.php' : []
),
```

- [ ] If the site has its own header snippet, make it call `snippet('base/fathom-analytics');`
      with no site ID, so the ID comes from config.
- [ ] Copy [examples/fathom.example.php](examples/fathom.example.php) to
      `site/config/fathom.example.php` and commit it.
- [ ] Add `/site/config/fathom.php` to `.gitignore`.

## 4. Cloudflare crawler figures

Guide: [cloudflare.md](cloudflare.md). Only for sites behind Cloudflare.

- [ ] Add the `cloudflare` option:

```php
'cloudflare' => array_merge(
    [
        'zoneId' => '…', // the zone's overview page in Cloudflare; not secret
        // 'hostname' => 'docs.example.org', // only if it differs from the site's own
    ],
    is_file(__DIR__ . '/cloudflare.php') ? require __DIR__ . '/cloudflare.php' : []
),
```

  On BSBI sites the zone is bsbi.org, so the zone ID is the same as bsbi-docs's.
- [ ] Copy [examples/cloudflare.example.php](examples/cloudflare.example.php) to
      `site/config/cloudflare.example.php` and commit it.
- [ ] Add `/site/config/cloudflare.php` to `.gitignore`. Check `/site/logs` is ignored too: the
      daily figures are saved there.

## 5. On each server (after deploying)

Tokens never go through git, so these are done by hand.

- [ ] Create `site/config/fathom.php` from the example, with a Fathom token that can read this
      site only.
- [ ] Create `site/config/cloudflare.php` from the example, with an Analytics-read token for the
      zone. One token can serve every site in the zone.
- [ ] Add a daily cron job, run from the site's root folder (the one holding `index.php` and
      `kirby/`):

```
php site/plugins/kirby-base/bin/cloudflare-crawler-snapshot.php
```

  Its first run saves the last 30 days. Cloudflare keeps only about 31 days on the free plan, so
  without the job, older figures are lost.
- [ ] Note when each token expires, and set a reminder to replace it.

## 6. Check the Stats panel

- [ ] Open **Stats** in the Panel. Visitors and AI referrals appear once the Fathom token is in
      place; the AI crawlers card fills in once the Cloudflare token is.
- [ ] Look at **Refused by the server**. A high figure for an open audience means the hosting
      company's firewall or bot protection is overriding the policy (see
      [cloudflare.md](cloudflare.md#the-hosting-companys-protections)). It applies per server, so
      each site can differ.
- [ ] Look at **Unverified**. These are mostly scanners using crawler names, which the server
      should be refusing.
