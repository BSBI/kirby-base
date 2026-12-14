<?php
/**
 * Sent (once) to the editor who scheduled a page when the scheduled run
 * cannot publish it, usually because a required field is empty
 * (bsbi-web#855). A site overrides it with its own
 * site/templates/emails/scheduled-publish-failed.text.php.
 *
 * @var list<array{title: string, problem: string, panelUrl: string}> $pages
 */
?>
Hello,

It was time to publish <?= count($pages) === 1 ? 'a page' : 'some pages' ?> you scheduled, but the website could not publish:

<?php foreach ($pages as $page) : ?>
- <?= $page['title'] ?>: <?= $page['problem'] ?>

  Open it in the Panel: <?= $page['panelUrl'] ?>

<?php endforeach ?>
Once you have fixed it, it will be published within five minutes: there is no need to schedule it again.
Anything else you scheduled for the same time has been published as normal.

With best wishes,
The website
