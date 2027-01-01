<?php

declare(strict_types=1);

namespace Tests\Integration\Livewire\Traits;

use App\Livewire\Admin\CalendarEvents\EditCalendarEvent;
use App\Livewire\Admin\CalendarEvents\ListCalendarEvents;
use App\Livewire\Admin\ChurchServices\AddToService;
use App\Livewire\Admin\ChurchServices\Concerns\EditsPlannedItems;
use App\Livewire\Admin\ChurchServices\Concerns\ManagesInboundEmailReview;
use App\Livewire\Admin\ChurchServices\Concerns\ManagesSectionPublication;
use App\Livewire\Admin\ChurchServices\Concerns\ReviewsServiceSections;
use App\Livewire\Admin\ChurchServices\ReviewChurchServiceProposalQueue;
use App\Livewire\Admin\ChurchServices\ShowChurchService;
use App\Livewire\Admin\ChurchServices\ShowSong;
use App\Livewire\Admin\Components\MediaUploadField;
use App\Livewire\Admin\MediaUpload;
use App\Livewire\Admin\Meetings\CreateMeeting;
use App\Livewire\Admin\Meetings\EditMeeting;
use App\Livewire\Admin\Meetings\ListMeetings;
use App\Livewire\Admin\Members\ManageMemberList;
use App\Livewire\Admin\Pages\CreatePage;
use App\Livewire\Admin\Pages\EditPage;
use App\Livewire\Admin\Pages\ListPages;
use App\Livewire\Admin\Preachers\CreatePreacher;
use App\Livewire\Admin\Preachers\EditPreacher;
use App\Livewire\Admin\Preachers\ListPreachers;
use App\Livewire\Admin\Rota\Concerns\EditsRotaEntries;
use App\Livewire\Admin\Rota\Concerns\MovesRotaSeries;
use App\Livewire\Admin\Rota\Concerns\OpensRotaSeries;
use App\Livewire\Admin\Rota\EditRotaNotices;
use App\Livewire\Admin\Rota\ManageRota;
use App\Livewire\Admin\Rota\MoveSeries;
use App\Livewire\Admin\Rota\PlanSeries;
use App\Livewire\Admin\Rota\PlanService;
use App\Livewire\Admin\Rota\ShowRotaSunday;
use App\Livewire\Admin\Rota\UndoMove;
use App\Livewire\Admin\Sermons\EditSermon;
use App\Livewire\Admin\Sermons\EditSermonThumbnails;
use App\Livewire\Admin\Sermons\ListSermons;
use App\Livewire\Admin\SermonSegmentReview;
use App\Livewire\Admin\Users\CreateUser;
use App\Livewire\Admin\Users\EditUser;
use App\Livewire\Admin\Users\ListUsers;
use App\Livewire\Forms\ChurchServiceFormData;
use App\Livewire\Forms\PageFormData;
use App\Livewire\Forms\SermonFormData;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithFilterableListing;
use App\Livewire\Traits\WithNotifications;
use App\Livewire\Traits\WithSchoolTerms;
use App\Livewire\Traits\WithSortableListing;
use App\Models\MediaProcessingLog;
use App\Models\RotaSunday;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\WithFileUploads;
use Livewire\Features\SupportPagination\HandlesPagination;
use Livewire\Form;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SplFileInfo;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

use function Livewire\invade;

/**
 * Pins the Option B (safety net) decision from the April 2026 review:
 * every Livewire component under App\Livewire\Admin MUST use the
 * WithAdminAuthorization trait, even though route middleware also enforces
 * admin access. This guards against the route group being silently
 * misconfigured in the future.
 *
 * ACTIONS records every action on those components as changing something or only affecting the
 * display. When you add an action, add it there; if it changes something, start it with
 * `$this->authorizeAdmin()`, or with a method of the component that does.
 *
 * An action is a method a browser can run, wherever the component gets it from:
 *  - every public method Livewire accepts a call to, from the class, a parent or a trait, Livewire's
 *    own pagination and upload traits included. `#[On]` listeners are always among these;
 *  - every public `updating*` and `updated*` hook, on the component or its form object: the browser
 *    runs them by changing a field.
 * Not actions: static methods, `render`, and the hooks Livewire runs itself and refuses to be
 * called (`mount`, `boot`, `hydrate*` and the like).
 *
 * Changing something means writing to the database or a file, deleting, queueing a job, sending a
 * message or calling an outside service. Altering only the open page (filters, a row not yet saved,
 * a pending choice) is display, whether or not the action checks. These tests cannot tell when an
 * action is recorded as the wrong kind.
 */
class AdminLivewireComponentsUseTraitTest extends TestCase
{
    use RefreshDatabase;

    /** Each action, under the class or trait whose file holds it. */
    private const array ACTIONS = [
        EditCalendarEvent::class => ['changes' => ['save']],
        ListCalendarEvents::class => ['changes' => ['categorize', 'syncCalendar']],
        AddToService::class => ['changes' => ['importPlan'], 'display' => ['resetEmailForm']],
        EditsPlannedItems::class => [
            'changes' => ['save'],
            'display' => ['addItem', 'removeItem', 'moveItemUp', 'moveItemDown', 'selectSong', 'updatedFormItems'],
        ],
        ManagesInboundEmailReview::class => [
            'changes' => ['approveEmail', 'retainEmailEvidence', 'reparseEmail', 'rejectEmail'],
            // Opens the create page with the email filled in; that page's own save does the approving.
            'display' => ['editAndApproveEmail'],
        ],
        ManagesSectionPublication::class => ['changes' => ['decideTalkReplacement', 'approve', 'reject', 'requeue']],
        ReviewsServiceSections::class => [
            'changes' => [
                'saveSection', 'setOutputEdge', 'keepOutputEdge', 'clearOutputEdge', 'confirmSection',
                'markServiceReviewed', 'confirmMerge', 'confirmInterruptedTalkMerge', 'splitSection',
            ],
            'display' => [
                'updatedSpeakerEdits', 'chooseSpeaker', 'chooseChurchAsSpeaker', 'checkOutputEdges',
                'initiateMerge', 'cancelMerge', 'initiateInterruptedTalkMerge', 'cancelInterruptedTalkMerge',
                // Read by the view.
                'speakerSuggestionsFor', 'openQuestionsFor', 'currentQuestionFor', 'canAnswerYes', 'refusedEdgeFor',
                'outputEdgePanelFor', 'talkEndingFor', 'sectionTypeOptions', 'serviceItemOptionsFor', 'preacherOptions',
            ],
        ],
        ReviewChurchServiceProposalQueue::class => [
            'changes' => ['applyDecisionRule', 'markClass'],
            'display' => ['selectClass', 'toggleProposal', 'clearSelection', 'startMarkingClass'],
        ],
        ShowChurchService::class => [
            'changes' => [
                'confirmSeparateTalks', 'answerEnsembleQuestion', 'answerEnsembleChoice', 'confirmRunSegment',
                'reviewSelectedEvidence', 'deleteUpload', 'confirmNoSermon',
            ],
            'display' => [
                'startEnsembleCorrection', 'addEnsembleCorrectionRow', 'removeEnsembleCorrectionRow',
                'startEditingOrderOfService', 'cancelEditingOrderOfService', 'selectAllPendingEvidence',
            ],
        ],
        ShowSong::class => ['changes' => ['addPassages', 'acceptPassage', 'removePassage', 'featureVideo', 'unfeatureVideo', 'toggleQuietRecording', 'deleteVideo']],
        MediaUploadField::class => ['changes' => ['upload', 'remove'], 'display' => ['updatedFile']],
        MediaUpload::class => [
            'changes' => ['uploadComplete', 'startProcessing', 'processAgain', 'joinParts', 'cancelProcessing', 'retryUpload'],
            'display' => [
                'updatedMediaType', 'updatedMediaFile', 'updatedWholeService', 'updatedInParts', 'cancelUpload', 'movePart',
                'checkProcessingStatus', 'handleUploadError',
                // Read by the view.
                'getImportIngressBlockedProperty', 'getImportIngressOperationProperty', 'getStatusMessageProperty',
                'getReviewLabelProperty', 'getStatusUrlProperty', 'getOffersPartsProperty',
            ],
        ],
        CreateMeeting::class => ['changes' => ['save']],
        EditMeeting::class => ['changes' => ['save']],
        ListMeetings::class => ['changes' => ['delete']],
        ManageMemberList::class => [
            'changes' => ['approveChanges', 'approveAccount', 'addEmail', 'removeEmail'],
            'display' => ['checkChanges', 'updatedPasted'],
        ],
        CreatePage::class => ['changes' => ['save']],
        EditPage::class => ['changes' => ['save']],
        ListPages::class => ['changes' => ['delete', 'deleteSelected']],
        CreatePreacher::class => ['changes' => ['save'], 'display' => ['updatedName']],
        EditPreacher::class => [
            'changes' => ['save', 'addAlias', 'removeAlias'],
            'display' => ['updatedName'],
        ],
        ListPreachers::class => ['changes' => ['delete']],
        EditsRotaEntries::class => [
            'changes' => ['saveService', 'saveSunday'],
            'display' => ['editService', 'editSunday', 'closeEditor', 'reopen'],
        ],
        EditRotaNotices::class => [
            'changes' => ['saveNotice', 'removeNotice', 'putBackNotice', 'useCalendarWords'],
            'display' => ['addNotice', 'editNotice', 'closeNotice'],
        ],
        ManageRota::class => [
            'changes' => ['addSundays'],
            'display' => ['revealSunday', 'thisSunday', 'previousDates', 'nextDates', 'showChosenDates', 'updated'],
        ],
        MoveSeries::class => ['changes' => ['save'], 'display' => ['updated']],
        MovesRotaSeries::class => ['display' => ['postpone', 'giveDates', 'undoMove', 'cancelMove', 'moveSaved']],
        OpensRotaSeries::class => ['display' => ['planSeries', 'showSeries', 'closeSeries']],
        PlanSeries::class => [
            'changes' => ['save'],
            'display' => ['updatedForm', 'fillBooks', 'preview', 'backToForm', 'toggleSunday'],
        ],
        UndoMove::class => ['changes' => ['save']],
        PlanService::class => [
            'changes' => ['save'],
            'display' => ['reopen', 'addItem', 'removeItem', 'moveItem', 'updated', 'chooseSong', 'changeSong'],
        ],
        SermonSegmentReview::class => ['changes' => ['confirmSegment', 'replaceSermon', 'keepSermon']],
        EditSermon::class => [
            'changes' => [
                'save', 'confirmRecordingReview', 'publish', 'setVideoVisibilityOverride', 'rerunVideoQualityAssessment',
            ],
            'display' => ['addPoint', 'removePoint', 'usePlannedPassage', 'refreshVideoQualityAssessment'],
        ],
        EditSermonThumbnails::class => [
            'changes' => ['selectThumbnailCandidate', 'regenerateThumbnails'],
            'display' => ['placeholder'],
        ],
        ListSermons::class => ['changes' => ['delete']],
        CreateUser::class => ['changes' => ['save']],
        EditUser::class => ['changes' => ['save']],
        ListUsers::class => ['changes' => ['delete', 'toggleAdmin']],

        ChurchServiceFormData::class => ['display' => ['updatedItems']],
        PageFormData::class => ['display' => ['updatedHeading']],
        SermonFormData::class => ['display' => ['updatedTitle']],

        WithAdminAuthorization::class => ['display' => ['callWithAdminAuthorization']],
        WithFilterableListing::class => ['display' => ['updated', 'updatedSearch', 'resetFilters']],
        WithNotifications::class => ['display' => ['success', 'error', 'warning']],
        WithSchoolTerms::class => ['display' => ['updatedChosenTerm', 'thisTerm', 'nextTerm']],
        WithSortableListing::class => ['display' => ['sort']],
        HandlesPagination::class => [
            'display' => [
                'queryStringHandlesPagination', 'getPage', 'previousPage', 'nextPage', 'gotoPage', 'resetPage', 'setPage',
            ],
        ],
        // Livewire's own: WithAdminAuthorization::callWithAdminAuthorization() checks before these run.
        WithFileUploads::class => [
            'changes' => ['_startUpload', '_finishUpload', '_removeUpload'],
            'display' => ['_uploadErrored'],
        ],
    ];

    /** The hooks Livewire refuses a browser's call to (SupportLifecycleHooks), less `updating*` and `updated*`. */
    private const string LIFECYCLE_HOOKS = '/^(mount|boot|booted|exception|hydrate.*|dehydrate.*|rendering|rendered|scriptSrc)$/';

    #[Test]
    public function every_admin_livewire_component_uses_the_admin_authorization_trait(): void
    {
        $missing = [];

        foreach (self::adminComponents() as $class) {
            if (! in_array(WithAdminAuthorization::class, class_uses_recursive($class), true)) {
                $missing[] = $class;
            }
        }

        $this->assertSame(
            [],
            $missing,
            "Admin Livewire components missing WithAdminAuthorization trait:\n - ".implode("\n - ", $missing)
        );
    }

    #[Test]
    public function every_section_publication_action_authorizes_before_working(): void
    {
        $source = file_get_contents((new ReflectionClass(ManagesSectionPublication::class))->getFileName());

        self::assertIsString($source);
        self::assertStringNotContainsString('method_exists($this, \'authorizeAdmin\')', $source);

        foreach (['approve', 'reject', 'requeue'] as $action) {
            self::assertMatchesRegularExpression(
                '/public function '.$action.'\b.*?\{\s*\$this->authorizeAdmin\(\);/s',
                $source,
                "The {$action} section publication action must authorize before mutating state."
            );
        }
    }

    #[Test]
    public function every_action_is_recorded_as_changing_something_or_only_affecting_the_display(): void
    {
        $actual = [];

        foreach (self::adminComponents() as $component) {
            foreach (self::actionsOf($component) as [$owner, $action]) {
                $actual[] = "{$owner}::{$action}";
            }
        }

        $recorded = [];

        foreach (self::ACTIONS as $owner => $kinds) {
            foreach (array_merge(...array_values($kinds)) as $action) {
                $recorded[] = "{$owner}::{$action}";
            }
        }

        self::assertSame(array_unique($recorded), $recorded, 'An action is recorded twice in ACTIONS.');

        $actual = array_unique($actual);
        self::assertSame([], array_values(array_diff($actual, $recorded)), 'Add these actions to ACTIONS, as changing something or as display.');
        self::assertSame([], array_values(array_diff($recorded, $actual)), 'Remove these actions from ACTIONS: they no longer exist.');
    }

    /**
     * The next test proves a non-admin is refused. This proves nothing runs before the refusal,
     * including work that test could not see, such as a deleted file.
     */
    #[Test]
    public function every_action_that_changes_something_checks_before_anything_else(): void
    {
        $late = [];

        foreach (self::changingActions() as $label => [$component, $action]) {
            if (! in_array($action, self::ACTIONS[WithFileUploads::class]['changes'], true) && ! self::checksFirst($component, $action)) {
                $late[] = $label;
            }
        }

        self::assertSame([], $late, 'Start these actions with $this->authorizeAdmin().');
    }

    /**
     * @param  class-string<Component>  $component
     */
    #[Test]
    #[DataProvider('changingActions')]
    public function a_non_admin_cannot_run_an_action_that_changes_something(string $component, string $action): void
    {
        config([
            'media-processing.section_publishing.enabled' => true,
        ]);

        // `Livewire::test()` skips the route's middleware, so any refusal is the action's own.
        $page = Livewire::actingAs(User::factory()->admin()->create())
            ->test($component, match ($component) {
                SermonSegmentReview::class => ['processingLog' => MediaProcessingLog::factory()->livestream()->manualReviewRequired()->create()],
                ShowRotaSunday::class => ['date' => '2027-01-03'],
                EditRotaNotices::class => ['sundayId' => RotaSunday::factory()->create()->id],
                default => $this->argumentsFor($component, 'mount'),
            });
        $arguments = $this->argumentsFor($component, $action);

        $this->actingAs(User::factory()->create(['is_admin' => false]));

        Queue::fake();
        Mail::fake();
        Notification::fake();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $page->call($action, ...array_values($arguments))->assertForbidden();

        // Other code can answer 403 too: Livewire does for an upload it did not sign.
        self::assertSame('Unauthorized', invade($page)->lastState->getResponse()->exception?->getMessage(), 'The refusal did not come from authorizeAdmin().');

        self::assertSame([], array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            static fn (string $query): bool => preg_match('/^\s*select\b/i', $query) !== 1,
        )), 'The action wrote to the database before it refused.');
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }

    /**
     * @return array<string, array{class-string<Component>, string}>
     */
    public static function changingActions(): array
    {
        $cases = [];

        foreach (self::adminComponents() as $component) {
            foreach (self::actionsOf($component) as [$owner, $action]) {
                if (in_array($action, self::ACTIONS[$owner]['changes'] ?? [], true)) {
                    $cases[str_replace('App\\Livewire\\Admin\\', '', $component)."::{$action}"] = [$component, $action];
                }
            }
        }

        return $cases;
    }

    /**
     * @return list<class-string<Component>>
     */
    private static function adminComponents(): array
    {
        $app = dirname(__DIR__, 4).'/app/';
        $components = [];

        /** @var SplFileInfo $file */
        foreach ((new Finder)->files()->in($app.'Livewire/Admin')->name('*.php')->sortByName() as $file) {
            $class = 'App\\'.str_replace([$app, '.php', '/'], ['', '', '\\'], $file->getPathname());

            if (is_subclass_of($class, Component::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $components[] = $class;
            }
        }

        return $components;
    }

    /**
     * @param  class-string<Component>  $component
     * @return list<array{string, string}> The class or trait that holds each action, and its name.
     */
    private static function actionsOf(string $component): array
    {
        $reflection = new ReflectionClass($component);
        $actions = [];

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (
                $method->getDeclaringClass()->getName() !== Component::class
                && ! $method->isStatic()
                && ! in_array($method->getName(), ['render', 'with'], true)
                && ! self::isLifecycleHook($component, $method->getName())
            ) {
                $actions[] = [self::ownerOf($method), $method->getName()];
            }
        }

        foreach ($reflection->getProperties() as $property) {
            $type = $property->getType();

            if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), Form::class)) {
                foreach ((new ReflectionClass($type->getName()))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                    if (preg_match('/^(updating|updated)/', $method->getName()) === 1) {
                        $actions[] = [self::ownerOf($method), $method->getName()];
                    }
                }
            }
        }

        return $actions;
    }

    /**
     * @param  class-string<Component>  $component
     */
    private static function isLifecycleHook(string $component, string $method): bool
    {
        if (preg_match(self::LIFECYCLE_HOOKS, $method) === 1) {
            return true;
        }

        foreach (class_uses_recursive($component) as $trait) {
            if (in_array($method, ['mount'.class_basename($trait), 'boot'.class_basename($trait), 'booted'.class_basename($trait)], true)) {
                return true;
            }
        }

        return false;
    }

    /** Reflection names the class that uses a trait; the record names the trait, so find it by its file. */
    private static function ownerOf(ReflectionMethod $method): string
    {
        $class = $method->getDeclaringClass()->getName();

        foreach (class_uses_recursive($class) as $trait) {
            if ((new ReflectionClass($trait))->getFileName() === $method->getFileName()) {
                return $trait;
            }
        }

        return $class;
    }

    /** Whether a method's first statement is authorizeAdmin(), or a call to a method of which that is true. */
    private static function checksFirst(string $component, string $name): bool
    {
        if ($name === 'authorizeAdmin') {
            return true;
        }

        $method = new ReflectionMethod($component, $name);
        $source = implode('', array_slice(
            (array) file((string) $method->getFileName()),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));
        $comments = '(?:\/\/[^\n]*\n\s*|\/\*.*?\*\/\s*)*';

        return preg_match('/^[^{]*\{\s*'.$comments.'\$this->(\w+)\(/s', $source, $first) === 1
            && $first[1] !== $name
            && method_exists($component, $first[1])
            && self::checksFirst($component, $first[1]);
    }

    /**
     * A value for each argument the browser would send. The rest are services, which Laravel supplies.
     *
     * @param  class-string<Component>  $component
     * @return array<string, mixed>
     */
    private function argumentsFor(string $component, string $method): array
    {
        $arguments = [];

        foreach (method_exists($component, $method) ? (new ReflectionMethod($component, $method))->getParameters() : [] as $parameter) {
            $type = $parameter->getType();
            $name = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';

            if (is_subclass_of($name, Model::class)) {
                $arguments[$parameter->getName()] = $name::factory()->create();
            } elseif (! class_exists($name) && ! interface_exists($name)) {
                $arguments[$parameter->getName()] = match ($name) {
                    'int' => 1,
                    'bool' => true,
                    default => 'x',
                };
            }
        }

        return $arguments;
    }
}
