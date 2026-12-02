# Attribution: getting credited when your content is found

When someone finds a page through a search engine or an AI tool answering a question, we want
the result to name the organisation that published it and link to the original page. kirby-base
gives every page what those systems use to do that:

- **A canonical link:** the one address to credit for the content.
- **Structured data:** a schema.org JSON-LD graph saying what the page is, which site it belongs
  to, when it was last revised, where it sits in the site and who published it.

Which crawlers may read a site is decided separately, by the crawler policy. See
[Crawlers, AI and robots.txt](crawlers.md). Attribution only helps where the crawler policy lets
the relevant audience in.

## What you get if you do nothing

- **Canonical link.** Every page (except the error page and pages showing a password form) gets
  `<link rel="canonical">` to its own URL, without query strings. Listing pages beyond the first
  keep their `?page=N`, because each page of a listing shows different items.
- **Page graph.** Every such page gets a `WebPage` node with its title, description, language,
  last-revised date and a breadcrumb from the home page down.
- **No publisher.** Without a `publisher` config option, nothing says who publishes the site.
  That is the most important thing to add.
- **WebSite.** The homepage's `WebSite` node gains an `@id` (`<site url>/#website`), which every
  page points at with `isPartOf`.

## Setting the publisher

Add a `publisher` option to `site/config/config.php`:

```php
'publisher' => [
    // The same id on every site the organisation runs, so they are seen as one publisher.
    // Defaults to url + '/#organization'.
    'id'            => 'https://bsbi.org/#organization',
    'name'          => 'Botanical Society of Britain and Ireland',
    'alternateName' => 'BSBI',
    'url'           => 'https://bsbi.org',
    'logo'          => 'https://docs.bsbi.org/assets/images/BSBI-long-colour.svg',
    // Official profiles elsewhere
    'sameAs'        => ['https://www.instagram.com/bsbibotany/', '…'],
    // Registration numbers, by what they are
    'identifiers'   => [
        'Registered charity number (England and Wales)' => '1152954',
        'Registered charity number (Scotland)'          => 'SC038675',
    ],
],
```

`name` and `url` are required. Every URL must be absolute.

**Use the same `id` on every site the organisation runs.** Search engines and AI tools then treat
those sites as one publisher, and credit from one site strengthens the others. For BSBI sites,
use `https://bsbi.org/#organization`, and copy the rest of the block from bsbi-docs' config.

With a publisher set:
- every page's graph includes the `Organization` and names it as `publisher`;
- the homepage's `WebSite` names it as `publisher`;
- article-type pages name it as `author` too. Google expects an author on articles, and the
  organisation is the author until a site decides to name individual people.

## Choosing page types

By default every page is a `WebPage`. Choose a more specific schema.org type by template:

```php
'structuredData' => [
    'types'   => ['content' => 'TechArticle', 'category' => 'CollectionPage'],
    'default' => 'WebPage',
],
```

Useful types:

| Type | Use it for |
|---|---|
| `TechArticle` | How-to and technical documentation |
| `Article` | General articles |
| `NewsArticle` | News |
| `BlogPosting` | Blog posts |
| `CollectionPage` | Pages that mostly list other pages |
| `FAQPage` | FAQs |
| `AboutPage` | An about page |
| `ContactPage` | A contact page |

Article types (`Article`, `TechArticle`, `NewsArticle`, `BlogPosting`, `ScholarlyArticle`) also
get a `headline` and an `author`.

## Where the values come from

| Property | Source |
|---|---|
| `name` / `headline` | The page title |
| `description` | The page's `description` field, falling back to the site description |
| `dateModified` | The page's `revisedDate` field if it has one, else the date the content file was last changed |
| `inLanguage` | The current language, as used for `<html lang>` |
| Breadcrumb | Home → the page's listed ancestors → the page |

So the simplest way to improve what is credited is good content: a clear title, a description
on every page, and a `revisedDate` kept up to date.

## Errors

The config is checked strictly. A missing `name`, a relative URL, or a type name that isn't a
schema.org type raises an error. That error is logged and emailed, and the page renders without
the affected structured data. It never fails the page.

## Checking it

- View the page source: look for `<link rel="canonical">` and the
  `<script type="application/ld+json">` blocks.
- Paste a page URL into the [schema.org validator](https://validator.schema.org/) or Google's
  [Rich Results Test](https://search.google.com/test/rich-results).
- The code lives in `classes/helpers/`: `PublisherIdentity`, `StructuredDataBuilder`,
  `SeoPolicy::canonicalUrl()` and `SiteIdentity`, all with unit tests in `tests/Unit/helpers/`.
  The Kirby wiring is in `KirbyBaseHelper` (`#region ATTRIBUTION`).

## A page shown at a second URL

If a site shows the same content at a second URL (bsbi-docs' `/manual/…` view, for example),
mark the copy `<meta name="robots" content="noindex, follow">`. Search engines and AI tools then
credit the original pages and still follow its links.
