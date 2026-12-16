# Using Kirby-base as a Kirby CMS plugin

- Install the plugin into your repository

> git submodule add https://github.com/jdrever/kirby-base.git site/plugins/kirby-base

- Create your own Kirby plugin for the additional code for the site, 
- including a composer.json file with an entry to require KirbyBase

```

"require": {
"open-foundations/kirby-base": "*"
},

```

# Architecture

## Service Helpers

KirbyBase ships eight focused service classes that encapsulate distinct concerns.
`KirbyBaseHelper` delegates to all of them internally and exposes the same public API
as before, so consuming sites require no changes.

| Service                  | Responsibility                                                                |
|--------------------------|-------------------------------------------------------------------------------|
| `KirbyFieldReader`       | Reading and type-coercing Kirby fields (page, site, structure, block, user)   |
| `ImageService`           | Resolving images, files, and documents from Kirby fields: thumbnails, srcsets, WebP/AVIF. Block snippets, which receive only `$block`, use the shared `ImageService::instance()` (one per App, as `UuidResolver::instance()`); the `blocks/cards` snippet is the example — a 400×300 `panel`-srcset crop when the block's `crop` toggle is on (the default), a width-only `default`-srcset thumbnail when it is off, SVGs served as they are. |
| `NavigationService`      | Building `WebPageLink` / `WebPageLinks` / `CoreLink` model objects            |
| `SearchService`          | Search query building, SQLite FTS5 search, analytics, and term highlighting   |
| `CollectionFilterService`| Filtering Kirby `Collection` and `Structure` objects                          |
| `UserService`            | User model building, permission checks, and user mutation                     |
| `PageWriter`             | Page writes — update, publish, unpublish, delete — on the object Kirby holds now. Kirby 5's storage is immutable: a write returns a new `Page` and the old object refuses further writes ("Storage for the page is immutable"), so a `Page` held across another write is stale. `KirbyBaseHelper::updatePage()`, `publishPage()`, `unpublishPage()` and `deletePage()` go through it; `currentPage()` gives the fresh object for reads. `updatePage(..., asCurrentUser: true)` writes as the logged-in user where an audit hook must record the person. Never call `$page->update()` directly in a consuming site. |
| `UuidResolver`           | Resolving `file://`/`page://` references with a short-lived miss list (one hour, or the `uuidResolver.missTtlSeconds` option), so a dangling reference does not walk the whole site on every request (bsbi-web#732); misses are logged to `logs/uuid-misses.log`. With `uuidResolver.scanContent: true`, a UUID not in Kirby's cache is found by `UuidContentScanner`, which reads the content and accounts folders' text files one at a time for the `Uuid:` line, instead of core's walk of the whole site index (which builds every page and needed over 200 MB on bsbi-web's 10,000+ pages; the scan stays near 12 MB) (bsbi-web#945). Off by default: the scan can't see virtual pages (built in code), so leave it off on a site that has them. Block snippets and `KirbyFieldReader` use it; site snippets can call `UuidResolver::instance()->fileFromField($field)`. **Never call core's `$field->toUrl()` or `->permalinksToUrls()` on a field that can hold a `page://`/`file://` link**: they look the UUID up directly, so a broken link walks the site on every render however often the resolver has recorded the miss (bsbi-web#941). Use `UuidResolver::instance()->linkUrl($field)` (link fields; `''` for a broken link) and `->permalinksToUrls($html)` (writer/text HTML; broken links left as they are) instead. Pair with the **Dangling references** maintenance task, and on localhost/staging the **UUID cache** task after copying content in (the **Cache** task keeps the UUID cache, so live never needs it). Not covered: UUIDs inside Kirbytext tags (`(link: page://…)`), which core resolves; the audit lists those too. |

You can instantiate the services directly in your own code if you want to use them
without going through `KirbyBaseHelper`:

```php
$fieldReader = new KirbyFieldReader(kirby(), site());
$userService = new UserService(kirby(), $fieldReader, fn () => isset($_COOKIE['kirby_session']));

$currentUser = $userService->getCurrentUser();
```

# Content Indexes

See [content-index.md](content-index.md) for a full guide to creating content indexes.

# Search

See [search.md](search.md) for the search index: the `allPages` collection it indexes,
and the optional Panel search.


# Extending KirbyBase

- Create a WebPage model class that extends BaseWebPage. Add the fields each page for your site will need.
- Then create whatever other specialised WebPage models you need that extend WebPage
- Create a KirbyHelper class that extends KirbyBaseHelper.
  - Implement getBasicPage to return your basic WebPage class.
  - Implement setBasicPage to populate the fields in your WebPage model
- Then implement setter functions in KirbyHelper for each of the specialised pages

## CoreLinks

- Create a CoreLinkTypes enum, and add has/get functions using the enum 
- to the WebPage model to allow easy handling of core links

```
    /**
     * @param CoreLinkType $linkType
     * @return bool
     */
    public function hasCoreLink(CoreLinkType $linkType): bool {
        $coreLink = $this->getCoreLink($linkType);
        return  ($coreLink->getStatus() !== false);
    }

    /**
     * returns null if no link found.  Use hasCoreLink to check first.
     * @param CoreLinkType $linkType
     * @return CoreLink
     */
    public function getCoreLink(CoreLinkType $linkType): CoreLink
    {
        return $this->coreLinks->getPage($linkType->value);
    }
```

## List blocks: lettered and roman numbering

The writer's list dropdown (list blocks and any writer with lists) offers **Ordered list
(a, b, c)**, **(A, B, C)**, **(i, ii, iii)** and **(I, II, III)** beside Bullet list and
Ordered list. Picking one turns the list under the cursor into that style, or starts one.
Picking "Ordered list" turns it back to 1. 2. 3.

- **How:** `index.js` replaces Kirby's own `orderedList` writer node (`writerNodes`, same
  name, so it wins) with one that has a `type` attribute and one dropdown entry per style,
  as the heading node does for H1–H6. It's one node type with an attribute rather than a
  node per style, because Kirby's convert-between-lists code only knows `bulletList` and
  `orderedList`: a separate node would nest a new list instead of converting.
- **Stored as** `<ol type="a" data-list-style="lower-alpha">` in the list HTML. Only the
  four allow-listed `type` values are read back when a list is loaded into the writer;
  anything else loads as plain numbers.
- **On the site:** nothing to do. The `type` attribute numbers the list in the browser
  unless a stylesheet sets `list-style-type` on `ol` or `li`.
- **In the Panel:** Kirby styles every writer `li` as decimal, so `index.css` restyles them
  by `data-list-style`. Not by `type`: HTML matches `type` values ignoring case, so
  `[type="a"]` can't tell a from A, and Chrome doesn't support the selector `s` flag.
- Only the list the cursor is in changes; lists inside it keep their own style.
- 3.68.0 had a separate "List style" select on the list block instead; 3.69.0 removes it.

## Lists and Pagination

- Use getSpecificModelList and pass into the parameter $modelListClass  the list class you want to create a 
list for, e.g. EventsList (it must extend BaseList)
- In that list class, overrride getItemType to return the class you want the list to be made up of, 
e.g. Event (it must extend BaseModel)
- If you're using a filter, create a Filter class (extending BaseFilter) to hold the parameters you can filter by, 
and implement a filter function based on the list class name, e.g. filterEventsList
- If you are using pagination, override UsePagination in the model list class.  
You can optionally also override getPaginationPerPage (which is 10 by default) and call the base/pagination snippet, 
passing in the getPagination() function for your class list 


## Forms

See [forms.md](forms.md) for a full guide to creating definition-based forms, including sections and conditional display.

## Menu Pages

Set up a collection called menuPages - this will be used to setMenuPages for the BaseWebPage class.

## File Links

If you want file links to download the associated file, you need to add a controller for file_link which calls the 
redirectToFile function, e.g:

```
    $helper = new KirbyHelper($kirby, $site, $page);
    $helper->redirectToFile($page);
```

## Sitemap

There is a route set for sitemap.xml to generate a sitemap. It leaves out:
- every template or uri in the config field `sitemapExclude`;
- members-area pages, and pages flagged noindex;
- anything robots.txt asks search engines not to fetch (`SeoPolicy::isBlockedForSearchEngines`, using the
  site's own robots.txt). A sitemap that lists a blocked page makes Search Console report "Indexed, though
  blocked by robots.txt".

Each URL is listed once, even if two pages share it.

## Crawlers, attribution and stats: setting up a site

[site-setup.md](site-setup.md) is a checklist for turning on the crawler policy, attribution,
Fathom and Cloudflare features below on a site, including what to do on each server.

## robots.txt

robots.txt is built from the site's crawler policy: which audiences (search engines, AI answering a question,
AI training, SEO tools, scrapers) may read the site, set in the `crawlers` config option and per page with the
`tabs/ai-access` tab. Pages needing a login or password are closed to every crawler automatically.
See [Crawlers, AI and robots.txt](crawlers.md).

## Attribution (canonical links and structured data)

Every page gets a canonical link and a schema.org graph (page type by template, publisher, breadcrumb, revised
date) so search engines and AI tools credit and link to it. Set the `publisher` and `structuredData` config
options. See [Attribution](attribution.md).

## Fathom Analytics and AI referrals

The `base/fathom-analytics` snippet reads the site ID from the `fathom` config option. With an API token in a
gitignored `site/config/fathom.php`, `bin/fathom-ai-report.php` reports the visits arriving from AI tools each
month. See [Fathom Analytics and AI referrals](fathom.md) for setup and the measurement process.

With a Cloudflare zone ID and Analytics-read token in the `cloudflare` option, the Stats area also shows what
crawlers actually fetch, including requests against robots.txt, saved daily by
`bin/cloudflare-crawler-snapshot.php`. See [Cloudflare crawler figures](cloudflare.md).

## Share previews (Open Graph)

The header's `og:description`, the text social media and chat apps show under a shared
link, is never left empty while the site has any text to give it. It is the first of:

1. the page's own `og_description` field;
2. the page's `description` (which itself falls back to the site's `description`);
3. the site's `og_description` field.

`BaseWebPage::getOpenGraphDescription()` makes the choice; `KirbyBaseHelper` sets the page's
own share text with `setOpenGraphDescription()` and the site's with
`setDefaultOpenGraphDescription()`.

## Login and password protection

There is a tab blueprint called permissions.yml which can be added to any page.

The requiredRoles field allows only users with specified roles to be able to access the page.
The optional requiredRolesUntil date ends that restriction: the page stays restricted up to and
including that day and is open to everyone from the next. It is worked out when the page is read
(no scheduled job), an empty or unreadable date keeps the restriction, and a page whose own
restriction has lapsed still falls under a restricted ancestor. `RoleRestriction::forPage()` is the
one rule, used by both `UserService::checkPagePermissions()` and `isPageCacheable()`, so a page is
only ever cached once it is public.
The password allows the setting of a simple password for that page only.

### Login page
The login functionality requires a page called login to be in the site root.  It should use the base/login snippet to 
display the login form.



## Error handling and alerting

When `debug` is off, `index.php` registers a global exception handler and a shutdown
handler so that nothing fails silently on live.

- **Unhandled exceptions** — anything that escapes Kirby's render flow — are wrapped in
  `UnhandledException` (`classes/helpers/`), which classifies them. A **server fault** is
  logged, emailed to `adminEmail`, and answered with the `error-500` template (admins see
  the exception detail, everyone else a generic apology). A **routing miss** — Kirby's
  router found no route for the path and method, which it reports as a plain `\Exception`
  with code 404 — is logged and answered with the `error-404` template, and **never
  alerts**: it is a request for a URL that has no route, not a fault. The usual source is a
  `HEAD` request to a Panel URL from a mail-client link scanner; the Panel registers no
  `HEAD` routes. The rule is the exact class, code and message prefix the router uses,
  so a Kirby `NotFoundException` escaping from application code still alerts, and so
  does a plain `\Exception` with code 404 thrown from anywhere else.
- **Fatal errors** (out of memory, parse errors) never reach the exception handler and
  are picked up by the shutdown handler via `FatalError`, which filters
  `error_get_last()` down to genuine fatals and reports them the same way.
- **Alerts are throttled** per distinct fault by `ErrorNotificationThrottle` (marker
  files under the logs root, window set by `errorNotificationWindowSeconds`), so a
  site-wide fault alerts once per window rather than once per visitor — an un-throttled
  flood can get the sending domain rate-limited and take the site's transactional mail
  down with it. The fingerprint is `message|file|line`.
- Alerts are skipped when the host starts with `localhost`.

# Testing

## Running the tests

```
vendor/bin/phpunit
```

Run a single test file:

```
vendor/bin/phpunit tests/Unit/helpers/UserServiceTest.php
```

## Test coverage

Unit tests live in `tests/Unit/` and follow the same namespace structure as the
classes they cover.

| Test class              | Covers                                                         |
|-------------------------|----------------------------------------------------------------|
| `KirbyFieldReaderTest`  | All field-reading methods across page, site, structure, block  |
| `SearchTextHelperTest`  | Search scoring, highlighting, stop-word filtering              |
| `UserServiceTest`       | Permission checks, user model building, session-cookie guards  |
| `UuidResolverTest`      | Miss list: record, short-circuit, expiry, hit wins, field helpers |
| `UuidResolverScanTest`, `UuidResolverScanMultilangTest`, `UuidResolverScanOffTest` | Uncached UUIDs found by the content scan without reading other pages: listed, unlisted, draft, page/site/draft files, multi-language file names, `_changes` skipped, look-alike lines passed over; without the option (the default), core walks |
| `KirbyFieldReaderLinkTest` | Link fields, text-block permalinks and the button block: intact links resolve as core does, a known broken one never walks the index (bsbi-web#941) |
| `DanglingReferenceAuditTaskTest`, `UuidCachePopulateTaskTest` | The two UUID maintenance tasks against a content fixture |

## Writing tests for service classes

Each service can be instantiated with a minimal in-memory Kirby App — no
filesystem content or running web server is needed. The pattern used throughout
the test suite is:

```php
self::$kirby = new App([
    'roots' => ['index' => $tmpDir, 'content' => $contentDir],
    'roles' => [
        ['name' => 'admin',  'title' => 'Admin'],
        ['name' => 'member', 'title' => 'Member'],
    ],
]);

$fieldReader = new KirbyFieldReader(self::$kirby, self::$kirby->site());
$service     = new UserService(self::$kirby, $fieldReader, fn () => false);
```

Pages are created in-memory with `Page::factory()` and users with
`\Kirby\Cms\User::factory()`, so no Kirby Panel or content files are required.

# Updates

## Changing the KirbyBase version number

You need to do this to update the plugin in your project

- Change the composer.json version number
- Commit that change, and add a tag with the version number
- Push that change, along with the new tag

## Getting the latest version of KirbyBase in your project

- Run composer update

## Design system
- See [design-system.md](design-system.md)

## Colour mode
- See [colour-mode.md](colour-mode.md)

## Cookie consent
- See [cookie-consent.md](cookie-consent.md)

## Custom fields
- See [custom-fields.md](custom-fields.md) (incl. `memberpassword`: stored passwords with Show and admin Reset)

## Personal Panel shortcuts
- See [panel-shortcuts.md](panel-shortcuts.md): "Add to my shortcuts" on every page, and a My shortcuts dashboard section

## Requirements

The following need to be in place for any site using KirbyBase

- Needs favicons in /assets/favicons - using https://realfavicongenerator.net/
- Needs bootstrap icons in /assets/images/icons - using https://icons.getbootstrap.com/

- [Geography](geography.md) — grid references to WGS84, postcode and Eircode locations, Leaflet map settings (`BSBI\WebBase\geo`)
- [Document storage](document-storage.md) — uploaded documents in S3, a local directory or memory, behind one interface
