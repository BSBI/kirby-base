<?php
/**
 * Sent (once) to the editor who scheduled a page when the scheduled run
 * cannot publish it, usually because a required field is empty
 * (bsbi-web#855). A site overrides it with its own
 * site/templates/emails/scheduled-publish-failed.html.php.
 *
 * @var list<array{title: string, problem: string, panelUrl: string}> $pages
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Your scheduled page could not be published</title>
</head>
<body>
<div style="font-family: sans-serif; max-width: 600px;">
  <p>Hello,</p>

  <p>It was time to publish <?= count($pages) === 1 ? 'a page' : 'some pages' ?> you scheduled, but the website could not publish:</p>

  <ul>
<?php foreach ($pages as $page) : ?>
    <li>
      <strong><?= html($page['title']) ?></strong>: <?= html($page['problem']) ?><br>
      <a href="<?= html($page['panelUrl']) ?>">Open it in the Panel</a>
    </li>
<?php endforeach ?>
  </ul>

  <p>Once you have fixed it, it will be published within five minutes: there is no need to schedule it again.
  Anything else you scheduled for the same time has been published as normal.</p>

  <p>With best wishes,<br>
  The website</p>
</div>
</body>
</html>
