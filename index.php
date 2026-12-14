<?php /** @noinspection PhpUnhandledExceptionInspection */

use BSBI\WebBase\helpers\ContentIndexDefinition;
use BSBI\WebBase\helpers\ContentIndexRegistry;
use BSBI\WebBase\helpers\ErrorNotificationThrottle;
use BSBI\WebBase\helpers\FatalError;
use BSBI\WebBase\helpers\FileArchiveService;
use BSBI\WebBase\helpers\FileLinkIndexHelper;
use BSBI\WebBase\helpers\ImageBankIndexHelper;
use BSBI\WebBase\helpers\FilteredFilesHelper;
use BSBI\WebBase\helpers\FilteredPagesHelper;
use BSBI\WebBase\helpers\FormSubmissionIndexDefinition;
use BSBI\WebBase\helpers\GlossaryPanelService;
use BSBI\WebBase\helpers\GlossaryService;
use BSBI\WebBase\helpers\KirbyBaseHelper;
use BSBI\WebBase\helpers\KirbyInternalHelper;
use BSBI\WebBase\helpers\ListStyleSanitizing;
use BSBI\WebBase\helpers\PanelPasswordResetService;
use BSBI\WebBase\helpers\PanelShortcuts;
use BSBI\WebBase\helpers\SearchIndexHelper;
use BSBI\WebBase\helpers\SearchService;
use BSBI\WebBase\helpers\StyleGuideService;
use BSBI\WebBase\helpers\UnhandledException;
use BSBI\WebBase\forms\FormBuilderOptions;
use BSBI\WebBase\forms\FormAnalysis;
use BSBI\WebBase\forms\FormLibraryPanel;
use BSBI\WebBase\forms\FormsInUse;
use BSBI\WebBase\forms\about\AboutAccess;
use BSBI\WebBase\forms\about\AboutKinds;
use BSBI\WebBase\forms\about\AboutKindSaver;
use BSBI\WebBase\forms\about\AboutLink;
use BSBI\WebBase\helpers\FormBuilderIndexDefinition;
use BSBI\WebBase\helpers\FormExtraSectionsIndexDefinition;
use BSBI\WebBase\helpers\IndexRebuilds;
use BSBI\WebBase\helpers\maintenance\CacheClearTask;
use BSBI\WebBase\helpers\maintenance\LogRetentionTask;
use BSBI\WebBase\helpers\maintenance\MaintenancePanel;
use BSBI\WebBase\helpers\maintenance\MaintenanceRegistry;
use BSBI\WebBase\helpers\maintenance\MediaCleanupTask;
use BSBI\WebBase\helpers\maintenance\UuidCachePopulateTask;
use BSBI\WebBase\helpers\maintenance\DanglingReferenceAuditTask;
use BSBI\WebBase\helpers\StatsPanel;
use Kirby\Cms\App as Kirby;
use Kirby\Cms\File;
use Kirby\Exception\PermissionException;
use Kirby\Panel\Ui\Item\PageItem;
use Kirby\Toolkit\I18n;
use Kirby\Toolkit\Tpl;

if (!function_exists('decodeFilteredSectionParam')) {
    /**
     * Reads a JSON-encoded query parameter for a filtered* section API route.
     *
     * A malformed value is logged and treated as empty. Without the log, a
     * corrupt `active` parameter is indistinguishable from "no filter selected",
     * so the route quietly returns every row — which is how an unencoded "&" in
     * a filter value went unnoticed.
     *
     * @param string $route Route pattern, for the log entry.
     * @param string $param Query parameter name.
     * @param string $default Default raw JSON when the parameter is absent.
     * @return array<mixed>
     */
    function decodeFilteredSectionParam(string $route, string $param, string $default): array
    {
        $raw     = get($param, $default);
        $decoded = FilteredPagesHelper::decodeJsonParam(is_string($raw) ? $raw : $default);

        if ($decoded === null) {
            KirbyBaseHelper::writeToLogFile(
                'errors',
                $route . ': could not decode the "' . $param . '" parameter; ignoring it'
            );
            return [];
        }

        return $decoded;
    }
}

$pluginConfig = [
    'areas' => [
        // Extends Kirby's own site area with the "Add to my shortcuts" page
        // view button (kirby-base#75). Sites list `myshortcut` in their
        // panel.viewButtons.page option to show it; see
        // documentation/panel-shortcuts.md.
        'site' => function (): array {
            return ['buttons' => ['page.myshortcut' => PanelShortcuts::viewButton(...)]];
        },
    ],
    'translations' => [
        'en' => [
            'kirby-base.pagestats.headline' => 'Visits to this page',
            'kirby-base.pagestats.off' => 'Page figures are not switched on for this site.',
            'kirby-base.pagestats.notAllowed' => 'Page figures are shown to the roles that can see the Stats area.',
            'kirby-base.pagestats.noToken' => 'Page figures need a Fathom API token (see kirby-base documentation/fathom.md).',
            'kirby-base.pagestats.error' => 'Fathom could not be reached:',
            'kirby-base.pagestats.pagesOnly' => 'Page figures are only shown on pages.',
            'kirby-base.shortcuts.headline' => 'My shortcuts',
            'kirby-base.shortcuts.add' => 'Add to my shortcuts',
            'kirby-base.shortcuts.remove' => 'Remove from my shortcuts',
            'kirby-base.shortcuts.empty' => 'Use “Add to my shortcuts” at the top of any page to add it here.',
            'kirby-base.shortcuts.added' => '{title} added to your shortcuts',
            'kirby-base.shortcuts.removed' => '{title} removed from your shortcuts',
            'kirby-base.shortcuts.movedUp' => '{title} moved up',
            'kirby-base.shortcuts.movedDown' => '{title} moved down',
            'kirby-base.shortcuts.moveUp' => 'Move {title} up',
            'kirby-base.shortcuts.moveDown' => 'Move {title} down',
            'kirby-base.shortcuts.removeOne' => 'Remove {title} from your shortcuts',
            'kirby-base.shortcuts.full' => 'You already have {max} shortcuts. Remove one to add another.',
            'kirby-base.shortcuts.notFound' => 'That page could not be found.',
            'kirby-base.shortcuts.failed' => 'Your shortcuts could not be changed. Please try again.',
        ],
    ],
    'components' => [
        // File Archive files report their permanent URL from $file->url(), so writer
        // links, file blocks, feeds and the Panel all emit /files/<slug> without each
        // caller knowing (bsbi-web#570). Everything else falls through to Kirby.
        'file::url' => function (Kirby $kirby, File $file): string {
            $native = $kirby->nativeComponent('file::url');
            return FileArchiveService::fromKirby($kirby)
                ->resolveUrl($file, $native instanceof Closure ? $native : null);
        },
    ],
    'fields' => [
        'permanenturl' => require __DIR__ . '/fields/permanenturl.php',
        // A user's stored password: masked, Show, and an admin-only Reset (bsbi-web#869).
        'memberpassword' => require __DIR__ . '/fields/memberpassword.php',
        'formadjusttext' => require __DIR__ . '/fields/formadjusttext.php',
        'formadjustlines' => require __DIR__ . '/fields/formadjustlines.php',
        'maplocation' => [
            'props' => [
                'value' => function ($value = null) {
                    return \Kirby\Data\Yaml::decode($value);
                },
            ],
        ],
        // A users field whose picker narrows by full name (AND-of-words) instead
        // of Kirby's default OR-of-words search across name/email/role, which is
        // unusable on a site with thousands of users. Behaves identically to the
        // built-in `users` field in every other respect.
        'usernamesearch' => [
            'extends' => 'users',
            'methods' => [
                'userpicker' => function (array $params = []) {
                    $params['model'] = $this->model();
                    return (new \BSBI\WebBase\cms\UserNamePicker($params))->toArray();
                },
            ],
        ],
    ],
    'blueprints' => require __DIR__ . '/blueprints.php',
    'snippets' => require __DIR__ . '/snippets.php',
    'hooks' => require __DIR__ . '/hooks.php',
    'routes' => require __DIR__ . '/routes.php',
    'templates' => [
        'file_link' => __DIR__ . '/templates/file_link.php',
        'form_submission' => __DIR__ . '/templates/form_submission.php',
        'form_library' => __DIR__ . '/templates/form_library.php',
        'form_section' => __DIR__ . '/templates/form_library.php',
        'page_link' => __DIR__ . '/templates/page_link.php',
        'glossary_item' => __DIR__ . '/templates/glossary_item.php',
        'emails/form-notification.html' => __DIR__ . '/templates/emails/form-notification.html.php',
        'emails/form-notification.text' => __DIR__ . '/templates/emails/form-notification.text.php',
        'emails/password-reset-by-admin.html' => __DIR__ . '/templates/emails/password-reset-by-admin.html.php',
        'emails/password-reset-by-admin.text' => __DIR__ . '/templates/emails/password-reset-by-admin.text.php',
        'emails/scheduled-publish-failed.html' => __DIR__ . '/templates/emails/scheduled-publish-failed.html.php',
        'emails/scheduled-publish-failed.text' => __DIR__ . '/templates/emails/scheduled-publish-failed.text.php',
        'search_log' => __DIR__ . '/templates/search_log.php',
    ],
    'controllers' => [
        'image_bank' =>  require __DIR__ . '/controllers/image_bank.php',
        'file_link' =>  require __DIR__ . '/controllers/file_link.php',
        'page_link' =>  require __DIR__ . '/controllers/page_link.php',
    ],
    'collections' => [
        'formSubmissions' => require __DIR__ . '/collections/formSubmissions.php',
        'formBuilders' => require __DIR__ . '/collections/formBuilders.php',
        'formExtraSections' => require __DIR__ . '/collections/formExtraSections.php',
    ],
    'siteMethods' => [
        /**
         * Form type choices for panel-built forms (stored value => label): the
         * Form library's Form types list, plus types on older submissions.
         *
         * @return array<string, string>
         */
        'formTypes' => function (): array {
            return FormBuilderOptions::formTypeChoices(kirby());
        },
        /**
         * "Report as" export columns in use, offered on form questions.
         *
         * @return list<string>
         */
        'formReportColumns' => function (): array {
            return FormBuilderOptions::reportColumnsInUse(kirby());
        },
        /**
         * Every panel-built form, page UUID => "Title (Parent)", e.g. to copy
         * one when creating a new form.
         *
         * @return array<string, string>
         */
        'formBuilderChoices' => function (): array {
            return FormBuilderOptions::formBuilderChoices(kirby());
        },
        /**
         * The kinds of page feedback can be about (option `forms.aboutKinds`),
         * kind => label, for a form's "Feedback is about".
         *
         * @return array<string, string>
         */
        'formAboutKinds' => function (): array {
            return array_map(static fn(array $kind): string => $kind['label'], (new AboutKinds(kirby()))->all());
        },
        /**
         * Choices for a question's "Fill from the link": its title, its date,
         * and the details the kinds list (e.g. Led by), value => label.
         *
         * @return array<string, string>
         */
        'formAboutFillOptions' => function (): array {
            return (new AboutKinds(kirby()))->fillOptions();
        },
    ],
    'pageMethods' => [
        /**
         * Choices for a form section's "Only show this section when…" select:
         * `key:answer` => "Question: Answer (Section)" for every radio and
         * dropdown question on this (panel-built) form, as last saved.
         *
         * @return array<string, string>
         */
        'formConditionChoices' => function (): array {
            return FormBuilderOptions::conditionChoicesFor($this);
        },
        /**
         * Choices for a library section's "Leave out these questions": every
         * question of the library sections on this form, as last saved.
         *
         * @return array<string, string>
         */
        'formLeaveOutChoices' => function (): array {
            return FormBuilderOptions::leaveOutChoicesFor($this);
        },
    ],
    'sections' => [
        'formproblems' => require __DIR__ . '/sections/formproblems.php',
        'formsectioncheck' => require __DIR__ . '/sections/formsectioncheck.php',
        'formsubmissionexport' => require __DIR__ . '/sections/formsubmissionexport.php',
        'formsubmissionsindex' => require __DIR__ . '/sections/formsubmissionsindex.php',
        'formsinuse' => require __DIR__ . '/sections/formsinuse.php',
        'formanalysis' => require __DIR__ . '/sections/formanalysis.php',
        'formaboutlinks' => require __DIR__ . '/sections/formaboutlinks.php',
        'quicklinks' => require __DIR__ . '/sections/quicklinks.php',
        'myshortcuts' => require __DIR__ . '/sections/myshortcuts.php',
        'pagestats' => require __DIR__ . '/sections/pagestats.php',
        'searchanalytics' => require __DIR__ . '/sections/searchanalytics.php',
        'searchindexstats' => require __DIR__ . '/sections/searchindexstats.php',
        'contentindexstats'   => require __DIR__ . '/sections/contentindexstats.php',
        'imagebankindexstats' => require __DIR__ . '/sections/imagebankindexstats.php',
        'translatedpages' => require __DIR__ . '/sections/translatedpages.php',
        'filteredpages'   => require __DIR__ . '/sections/filteredpages.php',
        'filteredfiles'   => require __DIR__ . '/sections/filteredfiles.php',
        'filearchivelinks' => require __DIR__ . '/sections/filearchivelinks.php',
        'styleguidecheck' => require __DIR__ . '/sections/styleguidecheck.php',
        'glossarylinks' => require __DIR__ . '/sections/glossarylinks.php',
        'glossaryaddtopages' => require __DIR__ . '/sections/glossaryaddtopages.php',
    ],
    'api' => [
        'routes' => [
            [
                // The logged-in user's Panel shortcuts (kirby-base#75). Every
                // shortcuts route acts on kirby()->user() only, never on a
                // user named in the request.
                'pattern' => 'kirby-base/shortcuts',
                'method'  => 'GET',
                'action'  => function (): array {
                    return ['shortcuts' => (new PanelShortcuts(kirby()))->list(PanelShortcuts::currentUser(kirby()))];
                },
            ],
            [
                // Body { page: page id, tab: Panel tab name or "" }.
                'pattern' => 'kirby-base/shortcuts/add',
                'method'  => 'POST',
                'action'  => function (): array {
                    $kirby = kirby();
                    $user = PanelShortcuts::currentUser($kirby);
                    $data = $kirby->request()->data();
                    $id = is_string($data['page'] ?? null) ? $data['page'] : '';
                    $page = $id === '' ? null : $kirby->site()->findPageOrDraft($id);
                    if (!$page instanceof \Kirby\Cms\Page || !$page->isAccessible()) {
                        throw new \Kirby\Exception\NotFoundException(
                            message: PanelShortcuts::text('notFound', 'That page could not be found.')
                        );
                    }
                    $shortcuts = new PanelShortcuts($kirby);
                    $shortcuts->add($user, $page, is_string($data['tab'] ?? null) ? $data['tab'] : '');
                    return ['saved' => true];
                },
            ],
            [
                // Body { uuid: page://… }.
                'pattern' => 'kirby-base/shortcuts/remove',
                'method'  => 'POST',
                'action'  => function (): array {
                    $kirby = kirby();
                    $uuid = $kirby->request()->data()['uuid'] ?? null;
                    $shortcuts = new PanelShortcuts($kirby);
                    $user = PanelShortcuts::currentUser($kirby);
                    if (is_string($uuid)) {
                        $shortcuts->remove($user, $uuid);
                    }
                    return ['saved' => false, 'shortcuts' => $shortcuts->list($user)];
                },
            ],
            [
                // Body { uuid: page://…, direction: -1 (up) or 1 (down) }.
                'pattern' => 'kirby-base/shortcuts/step',
                'method'  => 'POST',
                'action'  => function (): array {
                    $kirby = kirby();
                    $data = $kirby->request()->data();
                    $shortcuts = new PanelShortcuts($kirby);
                    $user = PanelShortcuts::currentUser($kirby);
                    $direction = ($data['direction'] ?? null) === -1 ? -1 : 1;
                    if (is_string($data['uuid'] ?? null)) {
                        $shortcuts->step($user, $data['uuid'], $direction);
                    }
                    return ['shortcuts' => $shortcuts->list($user)];
                },
            ],
            [
                // An admin resets a user's password from the memberpassword
                // field (bsbi-web#869); body { notify: bool } emails it to them.
                // Who may reset whom: PanelPasswordResetService.
                'pattern' => 'kirby-base/users/(:any)/reset-password',
                'method'  => 'POST',
                'action'  => function (string $id): array {
                    $notify = kirby()->request()->data()['notify'] ?? false;
                    return PanelPasswordResetService::fromKirby(kirby())->reset($id, $notify === true);
                },
            ],
            [
                // One form type's responses analysed, for the Forms page
                // (FormAnalysis); ?form=, ?from= / ?to= (Y-m-d) and ?about=
                // (a page:// UUID) filter, ?refresh=1 rebuilds the cached result.
                // Outside the Forms roles, only the feedback about one page the
                // user may see (AboutAccess), without the lists of other forms
                // and pages.
                'pattern' => 'forms/analysis',
                'method'  => 'GET',
                'action'  => function (): array {
                    $kirby = kirby();
                    $param = static fn(string $name): string => is_string(get($name)) ? trim((string) get($name)) : '';
                    $date = static fn(string $value): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
                    $about = preg_match('#^page://[A-Za-z0-9_-]+$#', $param('about')) === 1 ? $param('about') : '';
                    $access = new AboutAccess($kirby);
                    $formsRole = $access->isFormsRole($kirby->user());
                    if (!$formsRole) {
                        $subject = $about !== '' ? \Kirby\Uuid\Uuid::for($about)?->model() : null;
                        if ($param('form') !== '' || !$subject instanceof \Kirby\Cms\Page || !$access->canSee($kirby->user(), $subject)) {
                            throw new \Kirby\Exception\PermissionException('You are not allowed to see this feedback.');
                        }
                    }
                    $result = (new FormAnalysis($kirby))->cached(
                        $param('type'),
                        $param('form'),
                        $date($param('from')),
                        $date($param('to')),
                        get('refresh') === '1',
                        $about
                    );
                    return $formsRole ? $result : array_merge($result, ['forms' => [], 'subjects' => []]);
                },
            ],
            [
                // Pages a form's feedback can be about, for its "Link about…"
                // section's picker dialog (AboutKinds::picker()); ?form= the
                // form's page id, ?kinds=, ?search=, ?page=, ?limit=.
                'pattern' => 'forms/about/choices',
                'method'  => 'GET',
                'action'  => function (): array {
                    $kirby = kirby();
                    if (!FormLibraryPanel::isAllowed($kirby->user()?->role()->id(), FormLibraryPanel::roles($kirby))) {
                        throw new \Kirby\Exception\PermissionException('You are not allowed to make links to the forms.');
                    }
                    $formId = is_string(get('form')) ? trim((string) get('form')) : '';
                    $form = $formId === '' ? null : ($kirby->site()->findPageOrDraft($formId) ?? $kirby->site()->draft($formId));
                    if (!$form instanceof \Kirby\Cms\Page) {
                        return ['data' => [], 'pagination' => ['page' => 1, 'limit' => 20, 'total' => 0]];
                    }
                    $kinds = new AboutKinds($kirby);
                    $search = is_string(get('search')) ? mb_substr(trim((string) get('search')), 0, 100) : '';
                    // ?kinds= the ticks on the form, saved or not (known kinds only).
                    $asked = is_string(get('kinds')) ? array_map('trim', explode(',', (string) get('kinds'))) : null;
                    $chosen = $asked === null ? $kinds->forForm($form) : array_values(array_intersect($asked, array_keys($kinds->all())));
                    $number = static fn(string $name, int $default): int => is_numeric(get($name)) ? (int) get($name) : $default;
                    return $kinds->picker($chosen, $search, $number('page', 1), $number('limit', 20));
                },
            ],
            [
                // The signed link to a form about one page (AboutLink). A link
                // works only once the form is saved accepting the page's kind,
                // so this saves that tick if it isn't (AboutKindSaver), which is
                // why it is a POST. Returns `saved` (the link works) and
                // `savedNow` (this request saved the tick); form= the form's
                // page id, subject= the page's page:// UUID.
                'pattern' => 'forms/about/link',
                'method'  => 'POST',
                'action'  => function (): array {
                    $kirby = kirby();
                    if (!FormLibraryPanel::isAllowed($kirby->user()?->role()->id(), FormLibraryPanel::roles($kirby))) {
                        throw new \Kirby\Exception\PermissionException('You are not allowed to make links to the forms.');
                    }
                    $param = static fn(mixed $value): string => is_string($value) ? trim($value) : '';
                    $formId = $param($kirby->request()->get('form'));
                    $form = $formId === '' ? null : ($kirby->site()->findPageOrDraft($formId) ?? $kirby->site()->draft($formId));
                    $subjectId = $param($kirby->request()->get('subject'));
                    if (!$form instanceof \Kirby\Cms\Page || preg_match('#^page://([A-Za-z0-9_-]+)$#', $subjectId, $match) !== 1) {
                        return ['link' => ''];
                    }
                    $kinds = new AboutKinds($kirby);
                    $subject = \Kirby\Uuid\Uuid::for($subjectId)?->model();
                    $kind = $subject instanceof \Kirby\Cms\Page ? $kinds->kindOf($subject) : null;
                    if (!$subject instanceof \Kirby\Cms\Page || $kind === null) {
                        return ['link' => '', 'saved' => false];
                    }
                    $accepted = (new AboutKindSaver($kirby, $kinds))->accept($form, $kind);
                    return [
                        'link'     => (new AboutLink($kirby, $kinds))->link($form, $subject),
                        'saved'    => $accepted !== AboutKindSaver::REFUSED,
                        'savedNow' => $accepted === AboutKindSaver::SAVED,
                        'kind'     => $kind,
                        'kindLabel' => $kinds->labelOf($subject),
                    ];
                },
            ],
            [
                // Every form on the site, for the Forms page (FormsInUse);
                // ?refresh=1 rebuilds the cached list.
                'pattern' => 'forms/in-use',
                'method'  => 'GET',
                'action'  => function (): array {
                    $kirby = kirby();
                    if (!FormLibraryPanel::isAllowed($kirby->user()?->role()->id(), FormLibraryPanel::roles($kirby))) {
                        throw new \Kirby\Exception\PermissionException('You are not allowed to list the forms.');
                    }
                    return (new FormsInUse($kirby, FormsInUse::kindsFor($kirby)))->cached(get('refresh') === '1');
                },
            ],
            [
                'pattern' => 'filtered-files/options',
                'method'  => 'GET',
                'action'  => function (): array {
                    $params = FilteredFilesHelper::parseOptionsParams();
                    return FilteredFilesHelper::getOptions($params['filterDefs'], $params['modelId']);
                },
            ],
            [
                'pattern' => 'filtered-files/results',
                'method'  => 'GET',
                'action'  => function (): array {
                    $p = FilteredFilesHelper::parseResultsParams();
                    return FilteredFilesHelper::getResults(
                        $p['modelId'],
                        $p['filterDefs'],
                        $p['columnDefs'],
                        $p['active'],
                        $p['search'],
                        $p['sortField'],
                        $p['sortDir'],
                        $p['page'],
                        $p['pageSize']
                    );
                },
            ],
            [
                'pattern' => 'filtered-pages/options',
                'method'  => 'GET',
                'action'  => function (): array {
                    /** @var array<string, array<string, mixed>> $filterDefs */
                    $filterDefs = decodeFilteredSectionParam('filtered-pages/options', 'filters', '{}');
                    $modelId    = (string)get('model_id', '');
                    $template   = (string)get('template', '');
                    return FilteredPagesHelper::getOptions($filterDefs, $modelId, $template);
                },
            ],
            [
                'pattern' => 'glossary/preview-links',
                'method'  => 'GET',
                /**
                 * Preview the glossary links that could be added to a page.
                 *
                 * @return array{matches: array<int, array<string, string>>}|array{error: string}
                 */
                'action'  => function (): array {
                    $helper = new KirbyInternalHelper();
                    if (!$helper->isCurrentUserAdminOrEditor()) {
                        return ['error' => 'Not authorised'];
                    }
                    $pageId = get('page', '');
                    $page = is_string($pageId) ? kirby()->page($pageId) : null;
                    if ($page === null) {
                        return ['error' => 'Page not found'];
                    }
                    $service = new GlossaryPanelService(
                        kirby(),
                        kirby()->site(),
                        new GlossaryService(kirby(), kirby()->site())
                    );
                    return ['matches' => $service->previewForPage($page)];
                },
            ],
            [
                'pattern' => 'glossary/items',
                'method'  => 'GET',
                /**
                 * List glossary terms for the writer toolbar link picker.
                 *
                 * @return array{items: array<int, array{title: string, uuid: string, definition: string}>}|array{error: string}
                 */
                'action'  => function (): array {
                    $helper = new KirbyInternalHelper();
                    if (!$helper->isCurrentUserAdminOrEditor()) {
                        return ['error' => 'Not authorised'];
                    }
                    $service = new GlossaryService(kirby(), kirby()->site());
                    return ['items' => $service->getItemsForPicker()];
                },
            ],
            [
                'pattern' => 'glossary/apply-links',
                'method'  => 'POST',
                /**
                 * Apply editor-confirmed glossary links to a page's content.
                 *
                 * @return array{applied: int}|array{error: string}
                 */
                'action'  => function (): array {
                    $helper = new KirbyInternalHelper();
                    if (!$helper->isCurrentUserAdminOrEditor()) {
                        return ['error' => 'Not authorised'];
                    }
                    $pageId = get('page', '');
                    $page = is_string($pageId) ? kirby()->page($pageId) : null;
                    if ($page === null) {
                        return ['error' => 'Page not found'];
                    }
                    if ($page->permissions()->can('update') !== true) {
                        return ['error' => 'Not authorised'];
                    }
                    $rawSelections = get('selections', []);
                    if (!is_array($rawSelections)) {
                        return ['error' => 'Invalid selections'];
                    }
                    $selections = [];
                    foreach ($rawSelections as $selection) {
                        if (!is_array($selection)) {
                            continue;
                        }
                        $blockId = $selection['blockId'] ?? '';
                        $term = $selection['term'] ?? '';
                        if (is_string($blockId) && is_string($term)) {
                            $selections[] = ['blockId' => $blockId, 'term' => $term];
                        }
                    }
                    try {
                        $service = new GlossaryPanelService(
                        kirby(),
                        kirby()->site(),
                        new GlossaryService(kirby(), kirby()->site())
                    );
                        return ['applied' => $service->applyToPage($page, $selections)];
                    } catch (Throwable $e) {
                        KirbyBaseHelper::writeToLogFile('glossary-errors', 'Glossary apply failed: ' . $e->getMessage());
                        return ['error' => 'Applying links failed'];
                    }
                },
            ],
            [
                'pattern' => 'glossary/add-to-pages/candidates',
                'method'  => 'GET',
                /**
                 * List the page IDs the site-wide "Add to Pages" tool should scan.
                 *
                 * @return array{pages: string[], total: int}|array{error: string}
                 */
                'action'  => function (): array {
                    $helper = new KirbyInternalHelper();
                    if (!$helper->isCurrentUserAdminOrEditor()) {
                        return ['error' => 'Not authorised'];
                    }
                    $service = new GlossaryPanelService(
                        kirby(),
                        kirby()->site(),
                        new GlossaryService(kirby(), kirby()->site())
                    );
                    $pages = $service->getCandidatePageIds();
                    return ['pages' => $pages, 'total' => count($pages)];
                },
            ],
            [
                'pattern' => 'glossary/add-to-pages/scan',
                'method'  => 'POST',
                /**
                 * Read-only scan of a batch of pages for one glossary item's
                 * term. Nothing is persisted; matches are returned for editor
                 * review. Time-budgeted: the loop stops ~8 seconds in (after
                 * at least one page), under a set_time_limit(30) ceiling, so
                 * it may process only part of the sent list; `processed`
                 * tells the client where to resume.
                 *
                 * @return array{matches: array<int, array<string, string>>, processed: int}|array{error: string}
                 */
                'action'  => function (): array {
                    $helper = new KirbyInternalHelper();
                    if (!$helper->isCurrentUserAdminOrEditor()) {
                        return ['error' => 'Not authorised'];
                    }
                    set_time_limit(30);
                    $itemId = get('item', '');
                    $itemPage = is_string($itemId) ? kirby()->page($itemId) : null;
                    if ($itemPage === null || $itemPage->intendedTemplate()->name() !== 'glossary_item') {
                        return ['error' => 'Glossary item not found'];
                    }
                    $rawPages = get('pages', []);
                    if (!is_array($rawPages)) {
                        return ['error' => 'Invalid page list'];
                    }
                    $termValue = $itemPage->title()->value();
                    $term = is_string($termValue) ? $termValue : '';
                    $service = new GlossaryPanelService(
                        kirby(),
                        kirby()->site(),
                        new GlossaryService(kirby(), kirby()->site())
                    );
                    return $service->scanPagesForTerm($term, array_slice(array_values($rawPages), 0, 200));
                },
            ],
            [
                'pattern' => 'glossary/add-to-pages/apply',
                'method'  => 'POST',
                /**
                 * Apply editor-confirmed glossary links from the site-wide
                 * review step. Input is an ordered list of per-page selections
                 * ({page, blockIds}); only those blocks are linked. Appends
                 * per-page results to the item's change log. Time-budgeted:
                 * the loop stops ~8 seconds in (after at least one group),
                 * under a set_time_limit(30) ceiling, so it may process only
                 * part of the sent list; `processed` tells the client how
                 * many selection groups were handled.
                 *
                 * @return array{results: array<int, array<string, mixed>>, processed: int}|array{error: string}
                 */
                'action'  => function (): array {
                    $helper = new KirbyInternalHelper();
                    if (!$helper->isCurrentUserAdminOrEditor()) {
                        return ['error' => 'Not authorised'];
                    }
                    set_time_limit(30);
                    $itemId = get('item', '');
                    $itemPage = is_string($itemId) ? kirby()->page($itemId) : null;
                    if ($itemPage === null || $itemPage->intendedTemplate()->name() !== 'glossary_item') {
                        return ['error' => 'Glossary item not found'];
                    }
                    $rawSelections = get('selections', []);
                    if (!is_array($rawSelections)) {
                        return ['error' => 'Invalid selections'];
                    }
                    $termValue = $itemPage->title()->value();
                    $term = is_string($termValue) ? $termValue : '';
                    $service = new GlossaryPanelService(
                        kirby(),
                        kirby()->site(),
                        new GlossaryService(kirby(), kirby()->site())
                    );
                    $results = [];
                    $processed = 0;
                    $startedAt = microtime(true);
                    foreach (array_slice($rawSelections, 0, 100) as $selection) {
                        // time-budgeted: stop before the request runs long
                        // enough to freeze progress or hit PHP's execution
                        // limit; the client resumes from the reported count
                        if ($processed > 0 && microtime(true) - $startedAt > 8.0) {
                            break;
                        }
                        $processed++;
                        if (!is_array($selection)) {
                            continue;
                        }
                        $pageId = $selection['page'] ?? null;
                        $blockIds = $selection['blockIds'] ?? null;
                        if (!is_string($pageId) || !is_array($blockIds)) {
                            continue;
                        }
                        $blockIds = array_values(array_filter($blockIds, 'is_string'));
                        $page = kirby()->page($pageId);
                        if ($page === null || $page->permissions()->can('update') !== true) {
                            continue;
                        }
                        try {
                            $matches = $service->applyTermToPageBlocks($page, $term, $blockIds);
                        } catch (Throwable $e) {
                            KirbyBaseHelper::writeToLogFile(
                                'glossary-errors',
                                'Add to Pages failed for ' . $pageId . ': ' . $e->getMessage()
                            );
                            continue;
                        }
                        if ($matches === []) {
                            continue;
                        }
                        $titleValue = $page->title()->value();
                        $results[] = [
                            'date' => date('Y-m-d H:i'),
                            'page' => $page->id(),
                            'title' => is_string($titleValue) ? $titleValue : $page->id(),
                            'panelUrl' => $page->panel()->url(),
                            'applied' => count($matches),
                            'contexts' => array_map(
                                static fn (array $match): string => trim(
                                    $match['contextBefore'] . ' ' . $match['matchedText'] . ' ' . $match['contextAfter']
                                ),
                                $matches
                            ),
                        ];
                    }
                    if ($results !== [] && $itemPage->permissions()->can('update') === true) {
                        try {
                            $service->appendToItemLog($itemPage, $results);
                        } catch (Throwable $e) {
                            KirbyBaseHelper::writeToLogFile(
                                'glossary-errors',
                                'Add to Pages log update failed: ' . $e->getMessage()
                            );
                        }
                    }
                    return ['results' => $results, 'processed' => $processed];
                },
            ],
            [
                'pattern' => 'glossary/add-to-pages/clear-log',
                'method'  => 'POST',
                /**
                 * Clear a glossary item's "Add to Pages" change log.
                 *
                 * @return array{status: string}|array{error: string}
                 */
                'action'  => function (): array {
                    $helper = new KirbyInternalHelper();
                    if (!$helper->isCurrentUserAdminOrEditor()) {
                        return ['error' => 'Not authorised'];
                    }
                    $itemId = get('item', '');
                    $itemPage = is_string($itemId) ? kirby()->page($itemId) : null;
                    if ($itemPage === null || $itemPage->permissions()->can('update') !== true) {
                        return ['error' => 'Glossary item not found'];
                    }
                    try {
                        $itemPage->update(['addtopageslog' => '']);
                        return ['status' => 'ok'];
                    } catch (Throwable $e) {
                        KirbyBaseHelper::writeToLogFile('glossary-errors', 'Clearing Add to Pages log failed: ' . $e->getMessage());
                        return ['error' => 'Clearing the log failed'];
                    }
                },
            ],
            [
                'pattern' => 'style-guide/check',
                'method'  => 'POST',
                /**
                 * Check the given page's content against the style guide via Gemini.
                 *
                 * @return array{report: string}|array{error: string}
                 */
                'action'  => function (): array {
                    return StyleGuideService::check((string) get('pageId', ''));
                },
            ],
            [
                'pattern' => 'filtered-pages/results',
                'method'  => 'GET',
                'action'  => function (): array {
                    $modelId    = (string)get('model_id', '');
                    $template   = (string)get('template', '');
                    /** @var array<string, array<string, mixed>> $filterDefs */
                    $filterDefs = decodeFilteredSectionParam('filtered-pages/results', 'filters', '{}');
                    /** @var array<int, array<string, mixed>> $columnDefs */
                    $columnDefs = decodeFilteredSectionParam('filtered-pages/results', 'columns', '[]');
                    /** @var array<string, string> $active */
                    $active     = decodeFilteredSectionParam('filtered-pages/results', 'active', '{}');
                    $search     = (string)get('search', '');
                    $sortParts  = explode(' ', (string)get('sort', 'title asc'), 2);
                    $sortField  = $sortParts[0] ?? 'title';
                    $sortDir    = strtolower($sortParts[1] ?? 'asc') === 'desc' ? 'desc' : 'asc';
                    $page       = max(1, (int)get('page', 1));
                    $pageSize   = max(1, min(200, (int)get('page_size', 25)));

                    return FilteredPagesHelper::getResults(
                        $modelId,
                        $template,
                        $filterDefs,
                        $columnDefs,
                        $active,
                        $search,
                        $sortField,
                        $sortDir,
                        $page,
                        $pageSize
                    );
                },
            ],
            [
                'pattern' => 'search-log/clear',
                'method'  => 'POST',
                /**
                 * Delete every row in the SQLite-backed search query log.
                 *
                 * Search queries are potentially personal data, and the log
                 * file is carried along by full-site restores (e.g. onto
                 * staging) — so this gives admins a Panel-side way to wipe it
                 * without shelling in. Restricted to admins: authorisation is
                 * signalled by throwing Kirby's own PermissionException
                 * (rather than the `['error' => ...]` array a few other
                 * routes in this file return) because that is what actually
                 * produces an HTTP 403 — Api::render() reads the exception's
                 * httpCode when building the JSON response, where a plain
                 * array leaves the response at 200. The store is resolved by
                 * SearchService, the same way every other analytics method
                 * reads it, so this always clears the file the "Search
                 * Analytics" section is displaying.
                 *
                 * @return array{status: string, deleted: int}|array{error: string}
                 * @throws PermissionException If no admin user is authenticated
                 */
                'action'  => function (): array {
                    if (!(new KirbyInternalHelper())->doesCurrentUserHaveRole('admin')) {
                        throw new PermissionException('Not authorised');
                    }

                    try {
                        $service = new SearchService(kirby()->site(), kirby());
                        $deleted = $service->clearSearchLog();

                        return ['status' => 'ok', 'deleted' => $deleted];
                    } catch (Throwable $e) {
                        KirbyBaseHelper::writeToLogFile(
                            'search-log-errors',
                            'Clearing search log failed: ' . $e->getMessage()
                        );
                        return ['error' => 'Clearing the search log failed'];
                    }
                },
            ],
        ],
    ],
];

// Override panel page search with fast SQLite-backed search when enabled
if (option('search.panelSearch', false)) {
    $siteArea = $pluginConfig['areas']['site'];
    $pluginConfig['areas']['site'] = function () use ($siteArea): array {
            return $siteArea() + [
                'searches' => [
                    'pages' => [
                        'label' => I18n::translate('pages'),
                        'icon'  => 'page',
                        'query' => function (string|null $query, int $limit, int $page) {
                            if (empty($query)) {
                                return ['results' => [], 'pagination' => null];
                            }

                            try {
                                $searchIndex = new SearchIndexHelper();
                                $offset = ($page - 1) * $limit;
                                $searchResult = $searchIndex->searchAllPages($query, $limit, $offset);

                                $pageIds = $searchResult['results'];
                                $total = $searchResult['total'];

                                if (empty($pageIds)) {
                                    return ['results' => [], 'pagination' => null];
                                }

                                // Load Kirby page objects and filter to listable
                                $pages = pages($pageIds)->filter('isListable', true);

                                $results = $pages->values(
                                    fn ($p) => (new PageItem(page: $p, info: '{{ page.id }}'))->props()
                                );

                                return [
                                    'results'    => $results,
                                    'pagination' => [
                                        'page'   => $page,
                                        'total'  => $total,
                                        'limit'  => $limit,
                                        'pages'  => (int)ceil($total / $limit),
                                        'offset' => $offset,
                                    ]
                                ];
                            } catch (Throwable $e) {
                                error_log('Panel search failed, falling back to default: ' . $e->getMessage());

                                // Fall back to default Kirby panel search
                                return \Kirby\Panel\Controller\Search::pages($query, $limit, $page);
                            }
                        }
                    ]
                ]
            ];
    };
}

// Index stats panel area — opt-in via contentIndex.showIndexStatsPanel config
if (option('contentIndex.showIndexStatsPanel', false)) {
    if (!array_key_exists('areas', $pluginConfig)) {
        $pluginConfig['areas'] = [];
    }
    $pluginConfig['areas']['index-stats'] = function () {
        return [
            'label' => 'Indexes',
            'icon'  => 'chart',
            'menu'  => true,
            'link'  => 'index-stats',
            'views' => [
                [
                    'pattern' => 'index-stats',
                    'action'  => function () {
                        $searchStats = null;
                        try {
                            $searchHelper = new SearchIndexHelper();
                            $searchStats  = $searchHelper->getStats();
                        } catch (Throwable) {
                        }

                        $contentIndexes = [];
                        try {
                            foreach (ContentIndexRegistry::all() as $manager) {
                                $contentIndexes[] = $manager->getStats();
                            }
                        } catch (Throwable) {
                        }

                        $imageBankStats = null;
                        try {
                            if (ImageBankIndexHelper::isIndexReady()) {
                                $imageBankHelper = new ImageBankIndexHelper();
                                $imageBankStats  = $imageBankHelper->getStats();
                            }
                        } catch (Throwable) {
                        }

                        $fileLinkStats = null;
                        try {
                            if (FileLinkIndexHelper::isIndexReady()) {
                                $fileLinkHelper = new FileLinkIndexHelper();
                                $fileLinkStats  = $fileLinkHelper->getStats();
                            }
                        } catch (Throwable) {
                        }

                        return [
                            'component' => 'k-index-stats-view',
                            'title'     => 'Indexes',
                            'props'     => [
                                'searchStats'    => $searchStats,
                                'contentIndexes' => $contentIndexes,
                                'imageBankStats' => $imageBankStats,
                                'fileLinkStats'  => $fileLinkStats,
                            ],
                        ];
                    },
                ],
            ],
        ];
    };
}

// Stats panel area — opt-in via fathom.showPanel config. Registered straight after
// Indexes so it sits below it in the side menu. Visitors and page views from Fathom,
// visits from AI tools and the crawler policy; see documentation/fathom.md.
$pluginConfig['options']['cache.fathom'] = true;
// The built robots.txt (RobotsTxtCache): building it reads every page.
$pluginConfig['options']['cache.robots'] = true;
if (StatsPanel::isEnabled(option('fathom'))) {
    if (!array_key_exists('areas', $pluginConfig)) {
        $pluginConfig['areas'] = [];
    }
    $pluginConfig['areas'][StatsPanel::SLUG] = function () {
        return StatsPanel::area(kirby());
    };
    // $pluginConfig always defines api.routes (above), so append directly.
    $pluginConfig['api']['routes'][] = [
        'pattern' => StatsPanel::SLUG . '/refresh',
        'method'  => 'POST',
        'action'  => function () {
            return StatsPanel::dashboardProps(kirby(), true);
        },
    ];
}

// Form library panel area — opt-in via forms.libraryPanel config. A side-menu
// shortcut to the library page, shown to the forms.libraryRoles roles.
if (option('forms.libraryPanel', false)) {
    if (!array_key_exists('areas', $pluginConfig)) {
        $pluginConfig['areas'] = [];
    }
    $pluginConfig['areas']['form-library'] = function () {
        return FormLibraryPanel::area(kirby());
    };
}

// Maintenance panel area — opt-in via maintenance.showPanel config. Provides a live-safe
// "Reclaim disk" dashboard (dry-run preview → confirm → run) for the registered tasks.
if (option('maintenance.showPanel', false)) {
    if (!array_key_exists('areas', $pluginConfig)) {
        $pluginConfig['areas'] = [];
    }
    $pluginConfig['areas']['maintenance'] = function () {
        return [
            'label' => 'Maintenance',
            'icon'  => 'trash',
            'menu'  => true,
            'link'  => 'maintenance',
            'views' => [
                [
                    'pattern' => 'maintenance',
                    'action'  => function () {
                        return [
                            'component' => 'k-maintenance-view',
                            'title'     => 'Maintenance',
                            'props'     => MaintenancePanel::dashboardProps(kirby()),
                        ];
                    },
                ],
            ],
        ];
    };

    // $pluginConfig always defines api.routes (above), so append directly.
    $pluginConfig['api']['routes'][] = [
        'pattern' => 'maintenance/dashboard',
        'method'  => 'GET',
        'action'  => function () {
            return MaintenancePanel::dashboardProps(kirby());
        },
    ];
    $pluginConfig['api']['routes'][] = [
        'pattern' => 'maintenance/preview',
        'method'  => 'GET',
        'action'  => function () {
            return MaintenancePanel::previewOne(kirby());
        },
    ];
    $pluginConfig['api']['routes'][] = [
        'pattern' => 'maintenance/run',
        'method'  => 'POST',
        'action'  => function () {
            return MaintenancePanel::run(kirby());
        },
    ];
}

// The index rebuilds: POSTs through the API, so Kirby checks the session and CSRF (#52)
array_push($pluginConfig['api']['routes'], ...IndexRebuilds::apiRoutes());

Kirby::plugin('open-foundations/kirby-base', $pluginConfig);

// The list styles are stored as <ol type="a">; since Kirby 5.6 the list field's
// sanitizer would strip the attribute on save (bsbi-web#786, bsbi-web#937).
ListStyleSanitizing::allow();

// Register the generic maintenance tasks (site-specific ones register themselves).
if (option('maintenance.showPanel', false)) {
    try {
        MaintenanceRegistry::register(new LogRetentionTask(kirby()));
        MaintenanceRegistry::register(new CacheClearTask(kirby()));
        MaintenanceRegistry::register(new MediaCleanupTask(kirby()));
        MaintenanceRegistry::register(new UuidCachePopulateTask(kirby()));
        MaintenanceRegistry::register(new DanglingReferenceAuditTask(kirby()));
    } catch (Throwable $e) {
        error_log('Failed to register maintenance tasks: ' . $e->getMessage());
    }
}

// Register built-in form submissions index
try {
    ContentIndexRegistry::register(new FormSubmissionIndexDefinition());
} catch (Throwable $e) {
    error_log('Failed to register form submissions content index: ' . $e->getMessage());
}

// Register the panel-built forms index (form types and Report-as columns in use)
try {
    ContentIndexRegistry::register(new FormBuilderIndexDefinition(FormBuilderOptions::builderTemplates(kirby())));
} catch (Throwable $e) {
    error_log('Failed to register form builder content index: ' . $e->getMessage());
}

// Register the index of library sections used as extra sections on hand-written forms
try {
    ContentIndexRegistry::register(
        new FormExtraSectionsIndexDefinition(FormBuilderOptions::extraSectionsTemplates(kirby()))
    );
} catch (Throwable $e) {
    error_log('Failed to register form extra sections content index: ' . $e->getMessage());
}

// Register content indexes from site configuration
$contentIndexes = option('contentIndexes', []);
foreach ($contentIndexes as $definition) {
    if ($definition instanceof ContentIndexDefinition) {
        try {
            ContentIndexRegistry::register($definition);
        } catch (Throwable $e) {
            error_log('Failed to register content index "' . $definition->getName() . '": ' . $e->getMessage());
        }
    }
}

if (option('debug') === false) {
    /**
     * Sends an alert to the site admin, at most once per throttle window per distinct
     * fault.
     *
     * Un-throttled, a site-wide fault alerts once per request: every visitor hit
     * generates an email. That is enough to get the sending domain rate-limited, which
     * takes out the site's transactional mail (membership, payments, password resets)
     * along with the alert channel itself — the alerting amplifies the outage it exists
     * to report.
     *
     * @param string $fingerprint stable identifier for the fault, so distinct faults
     *                            each alert rather than the first masking the rest
     * @param string $subject email subject
     * @param string $bodyHtml email body
     */
    $notifyAdmin = static function (string $fingerprint, string $subject, string $bodyHtml): void {
        if (str_starts_with((string) ($_SERVER['HTTP_HOST'] ?? ''), 'localhost')) {
            return;
        }

        try {
            $window = option('errorNotificationWindowSeconds', ErrorNotificationThrottle::DEFAULT_WINDOW_SECONDS);

            $throttle = new ErrorNotificationThrottle(
                kirby()->root('logs') . '/error-throttle',
                is_numeric($window) ? (int) $window : ErrorNotificationThrottle::DEFAULT_WINDOW_SECONDS
            );

            if ($throttle->shouldNotify($fingerprint) === false) {
                return;
            }

            kirby()->email([
                'to' => option('adminEmail'),
                'from' => option('defaultEmail'),
                'subject' => $subject,
                'body' => ['html' => $bodyHtml],
            ]);
        } catch (Throwable) {
            // alerting must never break error handling
        }
    };

    // Set by the exception handler so the shutdown handler below does not report the
    // same failure a second time.
    $errorReported = false;

    // Set a global exception handler
    set_exception_handler(function (Throwable $exception) use ($notifyAdmin, &$errorReported) {
        $redirectUrl = $_SERVER['REDIRECT_URL'] ?? '';
        $pageUrl = is_string($redirectUrl) ? $redirectUrl : '';
        $unhandled = new UnhandledException($exception);
        $exceptionAsString = $unhandled->describe($pageUrl);

        error_log($exceptionAsString);

        // A routing miss (Kirby's router found no route — typically a HEAD request to a
        // Panel URL from a link scanner) is a 404, not a fault: logged, never alerted.
        if ($unhandled->shouldNotify()) {
            $notifyAdmin(
                $unhandled->fingerprint(),
                'Website Exception: ' . $exception->getMessage(),
                $unhandled->describeHtml($pageUrl)
            );
        }

        // Render the error page and pass the exception
        $kirby = Kirby::instance();
        $status = $unhandled->httpStatus();

        // Send the status line directly. This handler bypasses Kirby's normal
        // render/send flow, and Responder::code() only records the code for that flow
        // to apply later — so on its own it leaves the error page being served as 200,
        // which reports a dead site as healthy to uptime monitoring.
        if (headers_sent() === false) {
            http_response_code($status);
        }

        $kirby->response()->code($status); // keep the Responder in step for anything reading it

        // Only now mark the failure as reported. Doing it earlier would mean a fault in
        // the error page itself (below) is swallowed by the shutdown handler, which is
        // the exact silent-failure this handling exists to prevent.
        $errorReported = true;

        try {
            if ($unhandled->isRoutingMiss()) {
                echo Tpl::load(__DIR__ . '/templates/error-404.php');
            } else {
                echo Tpl::load(__DIR__ . '/templates/error-500.php', [
                    'userRole' => $kirby->user() ? $kirby->user()->role()->name() : '',
                    'exception' => $exceptionAsString,
                ]);
            }
        } catch (Throwable $renderFailure) {
            error_log('Error page failed to render: ' . $renderFailure->getMessage());
            $notifyAdmin(
                'error-page|' . $renderFailure->getMessage(),
                'Website error page failed to render',
                '<b>The error page itself failed to render:</b><br>' .
                    htmlspecialchars($renderFailure->getMessage())
            );
            echo 'A server error occurred.';
        }

        exit;
    });

    /**
     * Fatal errors — out of memory, parse errors, E_USER_ERROR — never reach
     * set_exception_handler. Without this they produce a blank or truncated page with no
     * log entry and no alert, making them the failures least likely to be noticed.
     */
    register_shutdown_function(function () use ($notifyAdmin, &$errorReported): void {
        if ($errorReported === true) {
            return;
        }

        $error = FatalError::fromLastError(error_get_last());

        if ($error === null) {
            return;
        }

        $redirectUrl = $_SERVER['REDIRECT_URL'] ?? '';
        $pageUrl = is_string($redirectUrl) ? $redirectUrl : '';
        $errorAsString = $error->describe($pageUrl);

        error_log($errorAsString);

        // Log and alert before attempting to render: an out-of-memory fatal may not
        // leave enough headroom to load a template, and the alert matters more.
        $notifyAdmin(
            $error->fingerprint(),
            'Website Fatal Error: ' . $error->message,
            "<b>A fatal error occurred:</b><br>" .
                "<b>Message</b>: " . htmlspecialchars($error->message) . "<br>" .
                "<b>File:</b> " . htmlspecialchars($error->file) . "<br>" .
                "<b>Line:</b> " . $error->line . "<br>" .
                "<b>Page:</b> " . htmlspecialchars($pageUrl)
        );

        // If output has already started the response cannot be salvaged — the visitor
        // gets truncated HTML and the status line is long gone. Only a keyword-based
        // uptime check will see this case; the log and alert above are all we can do.
        if (headers_sent() === true) {
            return;
        }

        http_response_code(500);

        try {
            echo Tpl::load(__DIR__ . '/templates/error-500.php', [
                'userRole' => '',
                'exception' => $errorAsString,
            ]);
        } catch (Throwable) {
            echo 'A server error occurred.';
        }
    });
}
