<?php

use App\ClickUp\UserClickUp;
use App\Enums\ConnectionStatus;
use App\Enums\IntakeStatus;
use App\Enums\RuleMatchType;
use App\Http\Controllers\OutlookAddinController;
use App\Http\Middleware\AuthenticateOutlookAddin;
use App\Intake\AttachmentStore;
use App\Intake\TriageResult;
use App\Jobs\UploadTaskAttachments;
use App\Models\IntakeAttachment;
use App\Models\IntakeItem;
use App\Models\IntakeRule;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Support\AddinToken;
use Tests\Support\FakeClickUp;
use Tests\Support\FakeGraph;

const REST_ID = 'AAMkAGI2-rest_id=';

beforeEach(function () {
    Sleep::fake();
    Storage::fake('local');
    Queue::fake();
    configureMicrosoftApp();
    configureClickUpApp();
    config(['intake.support_address' => 'helpdesk@guycolle.test']);
    AddinToken::fakeKeys();
});

function sidebarUser(array $attributes = []): User
{
    return User::factory()->connected()->clickUpConnected('owner-token', FakeClickUp::MEMBER_ID)->create($attributes)->fresh();
}

/**
 * The item msg-1 of FakeGraph::summary(), as imported via the category.
 */
function sidebarItem(User $owner, array $attributes = []): IntakeItem
{
    return IntakeItem::factory()->for($owner)->create([
        'graph_message_id' => 'msg-1',
        'internet_message_id' => '<msg-1@mail.example.test>',
        'subject' => 'AW: Offerte Website',
        'from_name' => 'Erika Beispiel',
        'from_email' => 'erika@example.test',
        'received_at' => '2026-11-01T08:00:00Z',
        'body_html' => '<p>Guten Tag</p>',
        ...$attributes,
    ]);
}

function sidebarAttachment(IntakeItem $item, string $graphId, string $name): IntakeAttachment
{
    $attachment = IntakeAttachment::factory()->for($item, 'item')->create(['graph_attachment_id' => $graphId, 'name' => $name, 'size' => 5]);
    $path = AttachmentStore::pathFor($attachment);
    Storage::disk('local')->put($path, 'Datei');
    $attachment->forceFill(['storage_path' => $path, 'selected_for_upload' => true])->save();

    return $attachment;
}

/**
 * @param  array<string, mixed>  $data
 */
function sidebarCall(User $user, string $uri, array $data = []): TestResponse
{
    return test()->withToken(AddinToken::make($user->entra_object_id))->postJson($uri, ['rest_id' => REST_ID, ...$data]);
}

/**
 * Graph routes for the open mail: the REST id resolves to the immutable id msg-1.
 *
 * @param  array<string, mixed>  $summary  overrides of the summary
 * @param  array<string, mixed>  $routes
 */
function fakeSidebarGraph(array $summary = [], array $routes = []): void
{
    FakeGraph::fake([
        'GET me/messages/'.REST_ID.'?*' => Http::response(FakeGraph::summary('msg-1', ['categories' => [], ...$summary])),
        ...$routes,
    ]);
}

function fakeSidebarClickUp(mixed $taskResponse = null): void
{
    FakeClickUp::fake([
        'POST list/*/task' => $taskResponse ?? Http::response(FakeClickUp::task()),
        ...FakeClickUp::workspaceRoutes(),
    ]);
}

/**
 * Routes to import msg-1 with two attachments and to set its category.
 *
 * @return array<string, mixed>
 */
function importRoutes(): array
{
    return [
        ...FakeGraph::messageRoutes(
            FakeGraph::message('msg-1'),
            [FakeGraph::fileAttachment('att-1', 'offerte.pdf', 5), FakeGraph::fileAttachment('att-2', 'logo.png', 5)],
            ['att-1' => '%PDF-', 'att-2' => 'PNG..'],
        ),
        'PATCH me/messages/msg-1' => fn (Request $r) => Http::response(['categories' => $r['categories']]),
    ];
}

/**
 * Graph requests that load mail content: the body or an attachment's bytes.
 */
function contentRequests(): int
{
    return Http::recorded(fn (Request $r): bool => str_starts_with($r->url(), 'https://graph.microsoft.com/')
        && (str_contains(FakeGraph::path($r), 'body') || str_ends_with(FakeGraph::path($r), '$value')))->count();
}

describe('page', function () {
    it('serves the sidebar without session cookie, with a strict policy and Outlook as frame', function () {
        $response = $this->get('/outlook-addin/taskpane.html');
        $csp = OutlookAddinController::csp();

        $response->assertOk()
            ->assertSee('appsforoffice.microsoft.com/lib/1/hosted/office.js', false)
            ->assertSee('api://client-id/access_as_user', false)
            ->assertHeader('Content-Security-Policy', $csp)
            ->assertHeaderMissing('X-Frame-Options')
            ->assertHeader('X-Robots-Tag');

        preg_match('/script-src ([^;]*)/', $csp, $scriptSrc);

        expect($response->headers->getCookies())->toBeEmpty()
            ->and($csp)->toContain("default-src 'self'")
            ->and($scriptSrc[1])->toBe("'self' https://appsforoffice.microsoft.com https://ajax.aspnetcdn.com/ajax/3.5/")
            ->and($csp)->toContain("connect-src 'self' https://login.microsoftonline.com")
            ->and($csp)->toContain("img-src 'self' data:")
            ->and($csp)->not->toContain('unsafe-eval')
            ->and($csp)->toContain('frame-ancestors https://outlook.office.com')
            ->and($csp)->toContain('https://outlook.cloud.microsoft');
    });

    it('says so when the app is not connected to Microsoft 365', function () {
        Setting::query()->delete();

        $this->get('/outlook-addin/taskpane.html')->assertOk()->assertSee('data-config="null"', false);
    });
});

describe('sign-in', function () {
    it('requires a bearer token', function () {
        $this->postJson('/api/outlook/items', ['rest_id' => REST_ID])
            ->assertUnauthorized()
            ->assertJson(['message' => 'Anmeldung fehlt. Bitte die Sidebar neu öffnen.']);
    });

    it('rejects a token that is not accepted, without a session cookie', function () {
        $user = sidebarUser();

        $response = $this->withToken(AddinToken::make($user->entra_object_id, ['aud' => 'other']))
            ->postJson('/api/outlook/items', ['rest_id' => REST_ID]);

        $response->assertUnauthorized()->assertJson(['message' => 'Die Anmeldung wurde nicht akzeptiert. Bitte die Sidebar neu öffnen.']);
        expect($response->headers->getCookies())->toBeEmpty();
    });

    it('rejects unknown and deactivated users', function () {
        $inactive = sidebarUser(['active' => false]);

        $this->withToken(AddinToken::make('44444444-4444-4444-4444-444444444444'))
            ->postJson('/api/outlook/items', ['rest_id' => REST_ID])
            ->assertForbidden()
            ->assertJsonPath('message', 'Du hast dich noch nie in ClickUp-Intake angemeldet. Bitte zuerst in der App anmelden.')
            ->assertJsonPath('app_url', url('/'));

        sidebarCall($inactive, '/api/outlook/items')
            ->assertForbidden()
            ->assertJsonPath('message', 'Dein Benutzer ist in ClickUp-Intake deaktiviert.');
    });

    it('answers 503 when the keys of the tenant cannot be loaded', function () {
        AddinToken::$keysResponse = Http::response([], 500);

        sidebarCall(sidebarUser(), '/api/outlook/items')
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'Die Anmeldung kann gerade nicht geprüft werden. Bitte später erneut versuchen.');
    });

    it('limits the requests per user with a German message', function () {
        $user = sidebarUser();

        // Without confirmation: answered 422, nothing happens, but the request counts.
        for ($i = 0; $i < AuthenticateOutlookAddin::REQUESTS_PER_MINUTE; $i++) {
            sidebarCall($user, '/api/outlook/items/discard')->assertUnprocessable();
        }

        sidebarCall($user, '/api/outlook/items/discard')
            ->assertTooManyRequests()
            ->assertJsonPath('message', 'Zu viele Anfragen. Bitte kurz warten.');

        // Another user has an own limit.
        sidebarCall(sidebarUser(), '/api/outlook/items/discard')->assertUnprocessable();
    });
});

describe('open', function () {
    it('previews a mail that is not in the intake without storing anything', function () {
        $user = sidebarUser();
        IntakeRule::factory()->create(['priority' => 1, 'match_type' => RuleMatchType::FromEmail, 'match_value' => 'erika@example.test', 'clickup_list_id' => '902', 'assignee_ids' => [FakeClickUp::OTHER_MEMBER_ID]]);
        fakeSidebarClickUp();
        fakeSidebarGraph(['subject' => 'AW: Offerte Website'], [
            'GET me/messages/msg-1/attachments*' => Http::response(['value' => [
                FakeGraph::fileAttachment('att-1', 'offerte.pdf', 2048),
                FakeGraph::fileAttachment('att-inline', 'bild.png', 10, ['isInline' => true]),
                FakeGraph::itemAttachment('att-mail', 'Weitergeleitet'),
                FakeGraph::referenceAttachment('att-link'),
                FakeGraph::fileAttachment('att-big', 'riesig.zip', 60 * 1024 * 1024),
            ]]),
        ]);

        $response = sidebarCall($user, '/api/outlook/items');

        $response->assertOk()
            ->assertJsonPath('state.item.in_intake', false)
            ->assertJsonPath('state.item.status', 'new')
            ->assertJsonPath('state.item.status_label', 'Nicht im Eingang')
            ->assertJsonPath('state.item.subject', 'AW: Offerte Website')
            ->assertJsonPath('state.item.from', 'Erika Beispiel <erika@example.test>')
            ->assertJsonPath('state.item.triage_url', null)
            ->assertJsonPath('state.task.name', 'Offerte Website')
            ->assertJsonPath('state.task.attachments.*.id', ['att-1', 'att-mail', 'att-link', 'att-big'])
            ->assertJsonPath('state.task.attachments.1.name', 'Weitergeleitet.eml')
            ->assertJsonPath('state.task.attachments.*.uploadable', [true, true, false, false])
            ->assertJsonPath('state.task.attachments.*.selected', [true, true, false, false])
            ->assertJsonPath('state.can', ['create_task' => true, 'forward' => true, 'discard' => false])
            ->assertJsonPath('state.clickup.state', 'ready')
            ->assertJsonPath('state.clickup.spaces', [[
                'name' => 'Kunden',
                'lists' => [['id' => '901', 'name' => 'Projekte / Website'], ['id' => '902', 'name' => 'Allgemein']],
            ]])
            ->assertJsonPath('state.clickup.defaults.list_id', '902')
            ->assertJsonPath('state.clickup.defaults.assignee_ids', [(string) FakeClickUp::OTHER_MEMBER_ID])
            ->assertJsonPath('state.priorities.0', ['value' => 1, 'label' => 'Dringend']);

        expect(IntakeItem::count())->toBe(0)
            ->and(IntakeAttachment::count())->toBe(0)
            ->and(Storage::disk('local')->allFiles('intake'))->toBe([])
            ->and(contentRequests())->toBe(0);

        Http::assertSent(fn (Request $r): bool => FakeGraph::path($r) === 'me/messages/'.REST_ID.'?$select=id,internetMessageId,subject,from,receivedDateTime,categories'
            && $r->header('Prefer') === ['IdType="ImmutableId"']
            && $r->header('Authorization') === ['Bearer access-token-valid']);
    });

    it('shows the item of a mail already in the intake, without loading its content', function () {
        $user = sidebarUser();
        $item = sidebarItem($user);
        sidebarAttachment($item, 'att-1', 'offerte.pdf');
        fakeSidebarClickUp();
        fakeSidebarGraph();

        sidebarCall($user, '/api/outlook/items')
            ->assertOk()
            ->assertJsonPath('state.item.in_intake', true)
            ->assertJsonPath('state.item.status', 'pending')
            ->assertJsonPath('state.item.triage_url', url("/eingang/{$item->id}"))
            ->assertJsonPath('state.task.attachments.0.id', 'att-1')
            ->assertJsonPath('state.can', ['create_task' => true, 'forward' => true, 'discard' => true])
            ->assertJsonMissingPath('state.item.body_html');

        expect(IntakeItem::count())->toBe(1);
        Http::assertNotSent(fn (Request $r): bool => str_contains(FakeGraph::path($r), 'attachments'));
    });

    it('never uses an item of another user', function () {
        $other = sidebarUser();
        $foreign = sidebarItem($other);
        $user = sidebarUser();
        fakeSidebarClickUp();
        fakeSidebarGraph(routes: ['GET me/messages/msg-1/attachments*' => Http::response(['value' => []])]);

        sidebarCall($user, '/api/outlook/items')->assertOk()->assertJsonPath('state.item.in_intake', false);

        expect($foreign->fresh()->status)->toBe(IntakeStatus::Pending);
    });

    it('shows a finished item without reopening it', function (IntakeStatus $status) {
        $user = sidebarUser();
        $item = sidebarItem($user, [
            'status' => $status,
            'processed_at' => now(),
            'outlook_category_synced_at' => now()->subDay(),
            'clickup_task_id' => $status === IntakeStatus::Created ? 'abc123' : null,
            'clickup_task_url' => $status === IntakeStatus::Created ? 'https://app.clickup.com/t/abc123' : null,
        ]);
        fakeSidebarGraph();

        sidebarCall($user, '/api/outlook/items')
            ->assertOk()
            ->assertJsonPath('state.item.is_final', true)
            ->assertJsonPath('state.can', ['create_task' => false, 'forward' => false, 'discard' => false])
            ->assertJsonPath('state.clickup', null)
            ->assertJsonPath('state.item.task_url', $status === IntakeStatus::Created ? 'https://app.clickup.com/t/abc123' : null);

        expect($item->fresh()->status)->toBe($status);
    })->with([IntakeStatus::Created, IntakeStatus::Forwarded, IntakeStatus::Discarded]);

    it('brings a discarded mail marked again with «ClickUp» back to triage, as the poll does', function () {
        $user = sidebarUser();
        $item = sidebarItem($user, [
            'status' => IntakeStatus::Discarded,
            'processed_at' => now()->subDay(),
            'outlook_category_synced_at' => now()->subDay(),
        ]);
        fakeSidebarClickUp();
        fakeSidebarGraph(['categories' => ['ClickUp']]);

        sidebarCall($user, '/api/outlook/items')
            ->assertOk()
            ->assertJsonPath('state.item.status', 'pending')
            ->assertJsonPath('state.can.create_task', true);

        expect($item->fresh()->status)->toBe(IntakeStatus::Pending);
    });

    it('explains a missing ClickUp connection with a link into the app', function () {
        $user = User::factory()->connected()->create()->fresh();
        sidebarItem($user);
        fakeSidebarGraph();

        sidebarCall($user, '/api/outlook/items')
            ->assertOk()
            ->assertJsonPath('state.clickup.state', UserClickUp::NOT_CONNECTED)
            ->assertJsonPath('state.clickup.connect_url', route('clickup.connect'));
    });

    it('explains a broken Microsoft connection', function () {
        $user = sidebarUser(['ms_connection_status' => ConnectionStatus::Broken]);
        Http::fake();

        sidebarCall($user, '/api/outlook/items')
            ->assertStatus(409)
            ->assertJsonPath('message', 'Die Verbindung zu Microsoft 365 ist unterbrochen. Bitte in der App neu anmelden.')
            ->assertJsonPath('app_url', url('/'));
    });

    it('explains Graph errors', function (int $status, int $expected, string $message) {
        $user = sidebarUser();
        FakeGraph::fake(['GET me/messages/*' => Http::response(['error' => ['code' => 'x']], $status)]);

        sidebarCall($user, '/api/outlook/items')
            ->assertStatus($expected)
            ->assertJsonPath('message', $message);
    })->with([
        'not found' => [404, 404, 'Die Mail wurde in deinem Postfach nicht gefunden. Die Sidebar funktioniert nur für Mails im eigenen Postfach.'],
        'throttled' => [429, 503, 'Microsoft 365 ist ausgelastet. Bitte gleich erneut versuchen.'],
        'unavailable' => [503, 503, 'Microsoft 365 ist ausgelastet. Bitte gleich erneut versuchen.'],
        'timeout' => [504, 503, 'Microsoft 365 ist ausgelastet. Bitte gleich erneut versuchen.'],
        'other' => [500, 502, 'Microsoft 365 hat mit Fehler 500 geantwortet.'],
    ]);

    it('drops a rejected Microsoft token and asks to try again', function () {
        $user = sidebarUser();
        FakeGraph::fake(['GET me/messages/*' => Http::response(['error' => ['code' => 'InvalidAuthenticationToken']], 401)]);

        sidebarCall($user, '/api/outlook/items')
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'Die Anmeldung bei Microsoft 365 wurde erneuert. Bitte erneut versuchen.');

        expect($user->fresh()->ms_access_token)->toBeNull()
            ->and($user->fresh()->ms_refresh_token)->not->toBeNull();
    });

    it('validates the REST id', function (mixed $restId) {
        $user = sidebarUser();
        Http::fake();

        sidebarCall($user, '/api/outlook/items', ['rest_id' => $restId])->assertUnprocessable();
        Http::assertNotSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://graph.microsoft.com/'));
    })->with(['missing' => null, 'path' => '../me/mailFolders', 'query' => 'abc?$top=1', 'too long' => str_repeat('a', 1025)]);
});

describe('create task', function () {
    it('imports a new mail, maps the chosen attachments and creates the task', function () {
        $user = sidebarUser();
        fakeSidebarClickUp();
        fakeSidebarGraph(routes: importRoutes());

        sidebarCall($user, '/api/outlook/items/task', [
            'task_name' => 'Offerte Website prüfen',
            'list_id' => '901',
            'assignee_ids' => [FakeClickUp::OTHER_MEMBER_ID],
            'due_date' => '2026-12-03',
            'priority' => 2,
            'attachment_ids' => ['att-1'],
            'add_comment' => true,
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'Task erstellt. Die Anhänge werden hochgeladen.')
            ->assertJsonPath('state.item.in_intake', true)
            ->assertJsonPath('state.item.status', 'creating')
            ->assertJsonPath('state.item.task_url', 'https://app.clickup.com/t/abc123')
            ->assertJsonPath('state.can.create_task', false);

        $request = Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), 'list/901/task'))->first()[0];
        expect($request['name'])->toBe('Offerte Website prüfen')
            ->and($request['assignees'])->toBe([FakeClickUp::OTHER_MEMBER_ID])
            ->and($request['priority'])->toBe(2)
            ->and($request['due_date'])->toBe(CarbonImmutable::parse('2026-12-03 12:00', 'Europe/Zurich')->getTimestampMs())
            ->and($request['due_date'])->toBe(1796295600000)
            ->and($request['due_date_time'])->toBeFalse()
            ->and($request['markdown_content'])->toContain('Guten Tag');

        $item = IntakeItem::sole();
        expect($item->status)->toBe(IntakeStatus::Creating)
            ->and($item->imported_at)->not->toBeNull()
            ->and($item->processed_by)->toBe($user->id)
            ->and($item->attachments()->where('graph_attachment_id', 'att-1')->sole()->selected_for_upload)->toBeTrue()
            ->and($item->attachments()->where('graph_attachment_id', 'att-2')->sole()->selected_for_upload)->toBeFalse();
        Queue::assertPushed(UploadTaskAttachments::class);
    });

    it('ignores attachment ids of other items', function () {
        $user = sidebarUser();
        $item = sidebarItem($user);
        $own = sidebarAttachment($item, 'att-1', 'offerte.pdf');
        $foreign = sidebarAttachment(sidebarItem(sidebarUser(), ['internet_message_id' => '<other@mail.example.test>']), 'att-foreign', 'fremd.pdf');
        $foreign->forceFill(['selected_for_upload' => false])->save();
        fakeSidebarClickUp();
        fakeSidebarGraph();

        sidebarCall($user, '/api/outlook/items/task', ['task_name' => 'Offerte', 'list_id' => '901', 'attachment_ids' => ['att-foreign', (string) $foreign->id]])
            ->assertOk()
            ->assertJsonPath('ok', true);

        expect($own->fresh()->selected_for_upload)->toBeFalse()
            ->and($foreign->fresh()->selected_for_upload)->toBeFalse()
            ->and($foreign->fresh()->item->status)->toBe(IntakeStatus::Pending);
    });

    it('refuses lists and members the user was not offered', function (array $input) {
        $user = sidebarUser();
        $item = sidebarItem($user);
        fakeSidebarClickUp();
        fakeSidebarGraph();
        app(UserClickUp::class)->options($user);

        sidebarCall($user, '/api/outlook/items/task', ['task_name' => 'Offerte', 'list_id' => '901', ...$input])
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', TriageResult::INVALID_SELECTION_MESSAGE);

        expect($item->fresh()->status)->toBe(IntakeStatus::Pending);
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST');
    })->with([
        'unknown list' => [['list_id' => '999']],
        'unknown member' => [['assignee_ids' => [777]]],
    ]);

    it('validates the fields', function (array $input, string $field) {
        $user = sidebarUser();
        Http::fake();

        sidebarCall($user, '/api/outlook/items/task', ['task_name' => 'Offerte', 'list_id' => '901', ...$input])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
        Http::assertNotSent(fn (Request $r): bool => ! str_starts_with($r->url(), 'https://login.microsoftonline.com/'));
    })->with([
        'no task name' => [['task_name' => ''], 'task_name'],
        'no list' => [['list_id' => ''], 'list_id'],
        'bad date' => [['due_date' => '03.12.2026'], 'due_date'],
        'bad priority' => [['priority' => 5], 'priority'],
    ]);

    it('reports a finished item instead of creating a second task', function () {
        $user = sidebarUser();
        sidebarItem($user, ['status' => IntakeStatus::Created, 'processed_at' => now(), 'outlook_category_synced_at' => now(), 'clickup_task_id' => 'abc123']);
        fakeSidebarClickUp();
        fakeSidebarGraph();

        sidebarCall($user, '/api/outlook/items/task', ['task_name' => 'Offerte', 'list_id' => '901'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Die Mail ist schon erledigt oder kann hier nicht bearbeitet werden.');

        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST');
    });

    it('asks to connect ClickUp first', function () {
        $user = User::factory()->connected()->create()->fresh();
        sidebarItem($user);
        fakeSidebarGraph();

        sidebarCall($user, '/api/outlook/items/task', ['task_name' => 'Offerte', 'list_id' => '901'])
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'Bitte zuerst ClickUp in der App verbinden.');
    });

    it('shows the error text when ClickUp fails', function () {
        $user = sidebarUser();
        sidebarItem($user);
        fakeSidebarClickUp(Http::response(['err' => 'x'], 400));
        fakeSidebarGraph();

        sidebarCall($user, '/api/outlook/items/task', ['task_name' => 'Offerte', 'list_id' => '901'])
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'Task nicht erstellt: ClickUp hat mit Fehler 400 geantwortet.')
            ->assertJsonPath('state.item.status', 'failed');
    });

    it('keeps a failed import visible and reports it', function () {
        $user = sidebarUser();
        fakeSidebarClickUp();
        fakeSidebarGraph(routes: ['GET me/messages/msg-1?*' => Http::response(['error' => ['code' => 'ErrorItemNotFound']], 404)]);

        $response = sidebarCall($user, '/api/outlook/items/task', ['task_name' => 'Offerte', 'list_id' => '901'])->assertServiceUnavailable();

        expect($response->json('message'))->toStartWith('Import fehlgeschlagen: Die Mail oder ein Anhang wurde in Outlook nicht mehr gefunden. Neuer Versuch ab ');

        expect(IntakeItem::sole()->status)->toBe(IntakeStatus::Failed);
        Http::assertNotSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://api.clickup.com/') && $r->method() === 'POST');
    });

    it('repeats a failed import of an unmarked mail once the wait is over', function () {
        $user = sidebarUser();
        fakeSidebarClickUp();
        $attachments = Http::sequence()
            ->push(['error' => ['code' => 'ServiceUnavailable']], 503)
            ->push(['error' => ['code' => 'ServiceUnavailable']], 503)
            ->push(['error' => ['code' => 'ServiceUnavailable']], 503)
            ->push(['error' => ['code' => 'ServiceUnavailable']], 503)
            ->push(['value' => [FakeGraph::fileAttachment('att-1', 'offerte.pdf', 5)]]);
        fakeSidebarGraph(routes: [
            'GET me/messages/msg-1/attachments/att-1/$value' => Http::response('%PDF-'),
            'GET me/messages/msg-1/attachments*' => $attachments,
            'GET me/messages/msg-1?*' => Http::response(FakeGraph::message('msg-1')),
            'PATCH me/messages/msg-1' => fn (Request $r) => Http::response(['categories' => $r['categories']]),
        ]);
        $input = ['task_name' => 'Offerte', 'list_id' => '901', 'attachment_ids' => ['att-1']];

        sidebarCall($user, '/api/outlook/items/task', $input)->assertServiceUnavailable();

        $item = IntakeItem::sole();
        expect($item->status)->toBe(IntakeStatus::Failed)->and($item->imported_at)->toBeNull();
        $loads = Http::recorded(fn (Request $r): bool => str_contains(FakeGraph::path($r), 'msg-1/attachments'))->count();

        // Before the wait is over: nothing is loaded, the message names the next attempt.
        sidebarCall($user, '/api/outlook/items/task', $input)
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'Import fehlgeschlagen: Microsoft 365 hat mit Fehler 503 geantwortet. Neuer Versuch ab '
                .$item->next_import_at->timezone('Europe/Zurich')->format('d.m.Y H:i').'.');
        expect(Http::recorded(fn (Request $r): bool => str_contains(FakeGraph::path($r), 'msg-1/attachments'))->count())->toBe($loads);

        $this->travelTo($item->next_import_at);

        sidebarCall($user, '/api/outlook/items/task', $input)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('state.item.status', 'creating');

        expect(IntakeItem::count())->toBe(1)
            ->and($item->fresh()->imported_at)->not->toBeNull()
            ->and($item->attachments()->sole()->selected_for_upload)->toBeTrue();
    });

    it('waits for an import that is running', function () {
        $user = sidebarUser();
        sidebarItem($user, ['imported_at' => null, 'status' => IntakeStatus::Pending]);
        fakeSidebarClickUp();
        fakeSidebarGraph();

        sidebarCall($user, '/api/outlook/items/task', ['task_name' => 'Offerte', 'list_id' => '901'])
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'Die Mail wird gerade importiert. Bitte gleich erneut versuchen.');

        Http::assertNotSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://api.clickup.com/'));
        Http::assertNotSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://graph.microsoft.com/')
            && ! str_starts_with(FakeGraph::path($r), 'me/messages/'.REST_ID));
    });

    it('uses the item the poll inserted at the same moment', function () {
        $user = sidebarUser();
        fakeSidebarClickUp();
        fakeSidebarGraph(routes: importRoutes());
        $polled = null;

        // The poll inserts the same mail between lookup and insert of the sidebar.
        IntakeItem::creating(function () use ($user, &$polled): void {
            if ($polled === null) {
                $polled = false;
                $polled = sidebarItem($user);
            }
        });

        sidebarCall($user, '/api/outlook/items/task', ['task_name' => 'Offerte', 'list_id' => '901'])->assertOk()->assertJsonPath('ok', true);

        expect(IntakeItem::count())->toBe(1)
            ->and($polled->fresh()->status)->toBe(IntakeStatus::Creating);
    });
});

describe('forward and discard', function () {
    it('imports and forwards to the support address after confirmation only', function () {
        $user = sidebarUser();
        fakeSidebarGraph(routes: [
            'POST me/messages/msg-1/forward' => Http::response(null, 202),
            ...importRoutes(),
        ]);

        sidebarCall($user, '/api/outlook/items/forward')->assertUnprocessable();
        expect(IntakeItem::count())->toBe(0);

        sidebarCall($user, '/api/outlook/items/forward', ['confirmed' => true, 'to' => 'attacker@example.test'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'An den Support weitergeleitet.')
            ->assertJsonPath('state.item.status', 'forwarded');

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/forward')
            && $r['toRecipients'] === [['emailAddress' => ['address' => 'helpdesk@guycolle.test']]]);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'PATCH' && $r['categories'] === ['Support ✓']);
    });

    it('does not forward without a support address', function () {
        config(['intake.support_address' => null]);
        $user = sidebarUser();
        Http::fake();

        sidebarCall($user, '/api/outlook/items/forward', ['confirmed' => true])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Es ist keine Support-Adresse eingerichtet.');
        Http::assertNotSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://graph.microsoft.com/'));
    });

    it('discards a mail in the intake after confirmation and removes the category', function () {
        $user = sidebarUser();
        $item = sidebarItem($user);
        fakeSidebarGraph(routes: [
            'GET me/messages/msg-1?*' => Http::response(['categories' => ['ClickUp', 'Rot']]),
            'PATCH me/messages/msg-1' => fn (Request $r) => Http::response(['categories' => $r['categories']]),
        ]);

        sidebarCall($user, '/api/outlook/items/discard')->assertUnprocessable();

        sidebarCall($user, '/api/outlook/items/discard', ['confirmed' => true])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'Mail verworfen.')
            ->assertJsonPath('state.item.status', 'discarded');

        expect($item->fresh()->status)->toBe(IntakeStatus::Discarded);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'PATCH' && $r['categories'] === ['Rot']);
    });

    it('stores nothing when discarding a mail that is not in the intake', function () {
        $user = sidebarUser();
        fakeSidebarGraph();

        sidebarCall($user, '/api/outlook/items/discard', ['confirmed' => true])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Die Mail ist nicht im Eingang. Es gibt nichts zu verwerfen.');

        expect(IntakeItem::count())->toBe(0);
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'PATCH');
    });
});
