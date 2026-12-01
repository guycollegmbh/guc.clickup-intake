<?php

namespace App\Http\Controllers;

use App\Intake\ImportFailed;
use App\Intake\OutlookSidebar;
use App\Intake\TriageActions;
use App\Intake\TriageResult;
use App\Microsoft\GraphException;
use App\Microsoft\MicrosoftConnectionBroken;
use App\Microsoft\MicrosoftTokenUnavailable;
use App\Models\IntakeItem;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * API of the Outlook sidebar (E12), behind AuthenticateOutlookAddin. Every call names the mail
 * by its REST id, always in the user's own mailbox. Thin: OutlookSidebar finds, previews or
 * imports the mail, TriageActions does the work and checks the policy (R12).
 *
 * Answers of the actions: {ok, message, state}. ok false with a German message if nothing or
 * not everything happened (item processed in the meantime, ClickUp not connected, failed).
 */
class OutlookSidebarController extends Controller
{
    /** REST ids of Outlook (convertToRestId, v2.0) are URL-safe base64. */
    private const REST_ID_PATTERN = '/^[A-Za-z0-9_=-]+$/';

    public function __construct(private OutlookSidebar $sidebar) {}

    public function open(Request $request): JsonResponse
    {
        $input = $request->validate([
            ...self::restIdRules(),
            'reload_clickup' => ['sometimes', 'boolean'],
        ]);
        $user = self::user($request);

        return $this->guard($user, fn (): JsonResponse => response()->json([
            'state' => $this->sidebar->open($user, $input['rest_id'], (bool) ($input['reload_clickup'] ?? false)),
        ]));
    }

    public function createTask(Request $request): JsonResponse
    {
        $input = $request->validate([
            ...self::restIdRules(),
            'task_name' => ['required', 'string', 'max:500'],
            'list_id' => ['required', 'string', 'max:64'],
            'assignee_ids' => ['sometimes', 'array', 'max:50'],
            'assignee_ids.*' => ['integer'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'priority' => ['nullable', 'integer', 'in:'.implode(',', array_keys(TriageActions::PRIORITIES))],
            'attachment_ids' => ['sometimes', 'array', 'max:500'],
            'attachment_ids.*' => ['string', 'max:512'],
            'add_comment' => ['sometimes', 'boolean'],
        ]);
        $user = self::user($request);

        return $this->guard($user, fn (): JsonResponse => $this->answer(
            $user,
            fn (): array => $this->sidebar->createTask($user, $input['rest_id'], $input),
            done: 'Task erstellt. Die Anhänge werden hochgeladen.',
            categoryPending: 'Task erstellt. Die Anhänge werden hochgeladen.',
        ));
    }

    public function forward(Request $request): JsonResponse
    {
        $input = $request->validate([...self::restIdRules(), 'confirmed' => ['accepted']]);
        $user = self::user($request);

        if (TriageActions::supportAddress() === null) {
            return self::error(409, 'Es ist keine Support-Adresse eingerichtet.');
        }

        return $this->guard($user, fn (): JsonResponse => $this->answer(
            $user,
            fn (): array => $this->sidebar->forward($user, $input['rest_id']),
            done: 'An den Support weitergeleitet.',
            categoryPending: 'An den Support weitergeleitet. Die Kategorie in Outlook wird beim nächsten Abgleich gesetzt.',
        ));
    }

    public function discard(Request $request): JsonResponse
    {
        $input = $request->validate([...self::restIdRules(), 'confirmed' => ['accepted']]);
        $user = self::user($request);

        return $this->guard($user, fn (): JsonResponse => $this->answer(
            $user,
            fn (): array => $this->sidebar->discard($user, $input['rest_id']) ?? [TriageResult::Skipped, null],
            done: 'Mail verworfen.',
            categoryPending: 'Mail verworfen. Die Kategorie in Outlook wird beim nächsten Abgleich angepasst.',
        ));
    }

    /**
     * @param  Closure(): array{0: TriageResult, 1: IntakeItem|null}  $action
     */
    private function answer(User $user, Closure $action, string $done, string $categoryPending): JsonResponse
    {
        try {
            [$result, $item] = $action();
        } catch (AuthorizationException) {
            return self::error(403, 'Die Mail ist schon erledigt oder kann hier nicht bearbeitet werden.');
        }

        // Only "Verwerfen" of a mail that is not in the intake: nothing stored, nothing to do.
        if ($item === null) {
            return self::error(409, 'Die Mail ist nicht im Eingang. Es gibt nichts zu verwerfen.');
        }

        $item->refresh();

        [$ok, $message] = match ($result) {
            TriageResult::Done => [true, $done],
            TriageResult::CategoryPending => [true, $categoryPending],
            TriageResult::OwnerInactive => [true, $done.' Die Kategorie in Outlook kann nicht mehr angepasst werden, weil der Benutzer deaktiviert ist.'],
            TriageResult::Failed => [false, $item->error ?? 'Fehlgeschlagen.'],
            TriageResult::Skipped => [false, 'Die Mail ist schon erledigt oder wird gerade bearbeitet.'],
            TriageResult::NotConnected => [false, 'Bitte zuerst ClickUp in der App verbinden.'],
            TriageResult::Busy => [false, 'ClickUp ist ausgelastet, bitte gleich erneut versuchen.'],
            TriageResult::InvalidSelection => [false, TriageResult::INVALID_SELECTION_MESSAGE],
        };

        return response()->json([
            'ok' => $ok,
            'message' => $message,
            'state' => $this->sidebar->state($item, $user),
        ]);
    }

    /**
     * German answers for Microsoft and import problems. Ids and status only in the log (R11c).
     *
     * @param  Closure(): JsonResponse  $call
     */
    private function guard(User $user, Closure $call): JsonResponse
    {
        try {
            return $call();
        } catch (MicrosoftConnectionBroken) {
            return self::error(409, 'Die Verbindung zu Microsoft 365 ist unterbrochen. Bitte in der App neu anmelden.', url('/'));
        } catch (MicrosoftTokenUnavailable) {
            return self::error(503, 'Microsoft 365 ist gerade nicht erreichbar. Bitte später erneut versuchen.');
        } catch (ImportFailed $e) {
            return self::error(503, $e->getMessage());
        } catch (GraphException $e) {
            Log::warning('Outlook sidebar could not read a mail.', ['user_id' => $user->id, 'status' => $e->status]);

            return match (true) {
                $e->isNotFound() => self::error(404, 'Die Mail wurde in deinem Postfach nicht gefunden. Die Sidebar funktioniert nur für Mails im eigenen Postfach.'),
                in_array($e->status, [429, 503, 504], true) => self::error(503, 'Microsoft 365 ist ausgelastet. Bitte gleich erneut versuchen.'),
                $e->status === 401 => self::error(503, 'Die Anmeldung bei Microsoft 365 wurde erneuert. Bitte erneut versuchen.'),
                $e->status === 0 => self::error(503, 'Microsoft 365 ist gerade nicht erreichbar. Bitte später erneut versuchen.'),
                default => self::error(502, "Microsoft 365 hat mit Fehler {$e->status} geantwortet."),
            };
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private static function restIdRules(): array
    {
        return ['rest_id' => ['required', 'string', 'max:1024', 'regex:'.self::REST_ID_PATTERN]];
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }

    private static function error(int $status, string $message, ?string $appUrl = null): JsonResponse
    {
        return response()->json(array_filter(['message' => $message, 'app_url' => $appUrl]), $status);
    }
}
