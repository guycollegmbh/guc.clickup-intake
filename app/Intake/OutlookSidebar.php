<?php

namespace App\Intake;

use App\ClickUp\UserClickUp;
use App\Enums\AttachmentType;
use App\Enums\IntakeStatus;
use App\Filament\Resources\IntakeItems\IntakeItemResource;
use App\Microsoft\GraphClient;
use App\Microsoft\GraphException;
use App\Microsoft\OutlookCategories;
use App\Microsoft\UserTokens;
use App\Models\IntakeAttachment;
use App\Models\IntakeItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Throwable;

/**
 * The Outlook sidebar (E12, addendum 2026-12-01). Works on the mail open in Outlook, given by
 * its REST id, always in the user's own mailbox (/me, E6).
 *
 * Opening only reads: a mail that is already in the intake shows its item, any other mail a
 * preview from the Graph summary and the attachment list (no body, no attachment content, no
 * row, no file). One exception, as in the poll: a discarded mail marked «ClickUp» again goes
 * back to pending (open()). The mail is imported, or a failed import repeated, only by "Task
 * erstellen" or "An Support weiterleiten", in the same request, then TriageActions does the
 * work with policy and lock. "Verwerfen" needs an item. Status changes happen only in
 * MessageImporter, ItemTransitions and TriageActions.
 *
 * Everything from the mail is returned as plain JSON values, the sidebar shows them as text
 * only. The mail HTML never leaves the app (R13).
 */
class OutlookSidebar
{
    public const NOT_IN_INTAKE = 'new';

    public function __construct(
        private UserTokens $tokens,
        private MessageImporter $importer,
        private AttachmentStore $store,
        private UserClickUp $clickUp,
        private TriageActions $actions,
        private MailMarkdown $markdown,
    ) {}

    /**
     * State of the open mail. A discarded item whose mail carries the category "ClickUp" again
     * goes back to triage, as the poll would do it (E7).
     *
     * Throws MicrosoftConnectionBroken or MicrosoftTokenUnavailable without a usable Microsoft
     * token, GraphException if the mail cannot be read.
     *
     * @return array<string, mixed>
     */
    public function open(User $user, string $restId, bool $reloadClickUp = false): array
    {
        [$graph, $summary] = $this->summary($user, $restId);
        $item = $this->importer->existing($user, $summary);

        if ($item?->status === IntakeStatus::Discarded && self::isMarked($summary)) {
            $item = $this->importer->import($user, $graph, $summary, now());
        }

        return $item !== null
            ? $this->state($item, $user, $reloadClickUp)
            : $this->preview($user, $graph, $summary, $reloadClickUp);
    }

    /**
     * "Task erstellen": imports the mail if needed, then TriageActions::createTask(). The
     * attachments are chosen by Graph attachment id (preview and item alike) and mapped to the
     * rows of this item only. The description is the mail as Markdown, as the triage page
     * proposes it.
     *
     * @param  array<string, mixed>  $input  validated: task_name, list_id, assignee_ids,
     *                                       due_date, priority, attachment_ids, add_comment
     * @return array{0: TriageResult, 1: IntakeItem}
     *
     * @throws ImportFailed
     */
    public function createTask(User $user, string $restId, array $input): array
    {
        $item = $this->importedItem($user, $restId);
        $attachmentIds = $item->attachments()
            ->whereIn('graph_attachment_id', array_map('strval', (array) ($input['attachment_ids'] ?? [])))
            ->pluck('id')
            ->all();

        return [$this->actions->createTask($item, $user, [
            ...$input,
            'attachment_ids' => $attachmentIds,
            'description' => $this->markdown->convert($item->body_html, $item->body_text),
        ]), $item];
    }

    /**
     * "An Support weiterleiten": imports the mail if needed (the intake keeps a record of the
     * forward, R6), then TriageActions::forwardToSupport().
     *
     * @return array{0: TriageResult, 1: IntakeItem}
     *
     * @throws ImportFailed
     */
    public function forward(User $user, string $restId): array
    {
        $item = $this->importedItem($user, $restId);

        return [$this->actions->forwardToSupport($item, $user), $item];
    }

    /**
     * "Verwerfen" for a mail in the intake. Null if the mail is not in the intake: nothing to
     * discard, nothing is stored.
     *
     * @return array{0: TriageResult, 1: IntakeItem}|null
     */
    public function discard(User $user, string $restId): ?array
    {
        [, $summary] = $this->summary($user, $restId);
        $item = $this->importer->existing($user, $summary);

        return $item === null ? null : [$this->actions->discard($item, $user), $item];
    }

    /**
     * Everything the sidebar shows for an item of the intake.
     *
     * @return array<string, mixed>
     */
    public function state(IntakeItem $item, User $actor, bool $reloadClickUp = false): array
    {
        $item->refresh();
        $gate = Gate::forUser($actor);
        $supportAddress = TriageActions::supportAddress();
        $canCreate = $gate->allows('createTask', $item);

        return [
            'item' => [
                'in_intake' => true,
                'status' => $item->status->value,
                'status_label' => $item->status->label(),
                'is_final' => $item->status->isFinal(),
                ...self::mailFields($item),
                'imported' => $item->imported_at !== null,
                'error' => $item->status === IntakeStatus::Failed ? $item->error : null,
                'task_url' => self::httpsUrl($item->clickup_task_url),
                'triage_url' => IntakeItemResource::getUrl('view', ['record' => $item->id]),
            ],
            'can' => [
                'create_task' => $canCreate,
                'forward' => $supportAddress !== null && $gate->allows('forward', $item),
                'discard' => $gate->allows('process', $item),
            ],
            'support_address' => $supportAddress,
            'task' => [
                'name' => TaskName::fromSubject($item->subject),
                'attachments' => $item->attachments()
                    ->where('is_inline', false)
                    ->orderBy('id')
                    ->get()
                    ->map(fn (IntakeAttachment $attachment): array => [
                        'id' => (string) $attachment->graph_attachment_id,
                        'name' => $attachment->name,
                        'description' => self::attachmentDescription($attachment),
                        'uploadable' => $attachment->isUploadable(),
                        'selected' => $attachment->selected_for_upload && $attachment->isUploadable(),
                    ])->values()->all(),
            ],
            'clickup' => $canCreate ? $this->clickUpState($item, $actor, $reloadClickUp) : null,
            'priorities' => self::priorities(),
        ];
    }

    /**
     * A mail that is not in the intake: summary and attachment list from Graph, nothing stored.
     * Pre-selection as for an item (rules match on sender and subject).
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function preview(User $user, GraphClient $graph, array $summary, bool $reloadClickUp): array
    {
        $draft = new IntakeItem([
            'subject' => $summary['subject'] ?? null,
            'from_name' => $summary['from']['emailAddress']['name'] ?? null,
            'from_email' => $summary['from']['emailAddress']['address'] ?? null,
            'received_at' => is_string($summary['receivedDateTime'] ?? null) ? CarbonImmutable::parse($summary['receivedDateTime'])->utc() : null,
        ]);
        $draft->setRelation('user', $user);
        $supportAddress = TriageActions::supportAddress();

        return [
            'item' => [
                'in_intake' => false,
                'status' => self::NOT_IN_INTAKE,
                'status_label' => 'Nicht im Eingang',
                'is_final' => false,
                ...self::mailFields($draft),
                'imported' => false,
                'error' => null,
                'task_url' => null,
                'triage_url' => null,
            ],
            'can' => [
                'create_task' => true,
                'forward' => $supportAddress !== null,
                'discard' => false,
            ],
            'support_address' => $supportAddress,
            'task' => [
                'name' => TaskName::fromSubject($draft->subject),
                'attachments' => $this->previewAttachments($user, $graph, (string) $summary['id']),
            ],
            'clickup' => $this->clickUpState($draft, $user, $reloadClickUp),
            'priorities' => self::priorities(),
        ];
    }

    /**
     * Names, types and sizes only (MessageImporter::ATTACHMENT_SELECT), never the content.
     * Inline images are left out as in the triage. Without the body, a picture referenced by cid
     * but not flagged isInline is listed here, the import then treats it as inline.
     *
     * @return list<array<string, mixed>>
     */
    private function previewAttachments(User $user, GraphClient $graph, string $messageId): array
    {
        $attachments = [];
        $next = 'me/messages/'.rawurlencode($messageId).'/attachments';
        $query = ['$select' => MessageImporter::ATTACHMENT_SELECT];
        $maxBytes = (int) config('intake.attachment_max_mb') * 1024 * 1024;

        for ($page = 1; $next !== null && $page <= MessageImporter::MAX_ATTACHMENT_PAGES; $page++) {
            $response = $this->read($user, fn (): array => $graph->get($next, $query));

            foreach ($response['value'] ?? [] as $data) {
                if (! is_array($data) || ($data['isInline'] ?? false) === true || ! is_string($data['id'] ?? null)) {
                    continue;
                }

                $type = match ($data['@odata.type'] ?? null) {
                    '#microsoft.graph.itemAttachment' => AttachmentType::Item,
                    '#microsoft.graph.referenceAttachment' => AttachmentType::Reference,
                    default => AttachmentType::File,
                };
                $name = MessageImporter::safeName((string) ($data['name'] ?? ''));
                $size = max(0, (int) ($data['size'] ?? 0));
                $tooLarge = $type !== AttachmentType::Reference && $size > $maxBytes;

                $attachments[] = [
                    'id' => $data['id'],
                    'name' => $type === AttachmentType::Item && ! Str::endsWith(Str::lower($name), '.eml') ? $name.'.eml' : $name,
                    'description' => match (true) {
                        $type === AttachmentType::Reference => 'Link in der Original-Mail',
                        $tooLarge => $this->store->tooLargeMessage(),
                        default => Number::fileSize($size, precision: 1),
                    },
                    'uploadable' => $type !== AttachmentType::Reference && ! $tooLarge,
                    'selected' => $type !== AttachmentType::Reference && ! $tooLarge,
                ];
            }

            $next = $response['@odata.nextLink'] ?? null;
            $query = [];
        }

        return $attachments;
    }

    /**
     * The item of the mail, imported now if it is not in the intake yet. Throws ImportFailed
     * with a German text if it cannot be used for an action yet.
     */
    private function importedItem(User $user, string $restId): IntakeItem
    {
        [$graph, $summary] = $this->summary($user, $restId);
        $existing = $this->importer->existing($user, $summary);

        if (($existing === null || $existing->imported_at === null) && ! $this->store->hasFreeSpace()) {
            throw new ImportFailed('Auf dem Server ist zu wenig Speicherplatz für Anhänge.');
        }

        // Also for an existing item: a failed import of a mail without the category is never
        // seen by the poll. import() handles wait, lock and claim, and leaves a running import
        // or a finished item alone.
        try {
            $item = $this->importer->import($user, $graph, $summary);
        } catch (UniqueConstraintViolationException) {
            // The poll inserted the same mail at the same moment: use its item.
            $item = $this->importer->import($user, $graph, $summary);
        }

        $item->refresh();

        if ($item->imported_at === null) {
            throw new ImportFailed(self::notImportedText($item));
        }

        return $item;
    }

    private static function notImportedText(IntakeItem $item): string
    {
        if ($item->status !== IntakeStatus::Failed) {
            return 'Die Mail wird gerade importiert. Bitte gleich erneut versuchen.';
        }

        $text = (string) $item->error;

        if ($item->next_import_at?->isFuture()) {
            $text .= ' Neuer Versuch ab '.$item->next_import_at->timezone(config('intake.display_timezone'))->format('d.m.Y H:i').'.';
        }

        return trim($text);
    }

    /**
     * @return array{0: GraphClient, 1: array<string, mixed>}
     */
    private function summary(User $user, string $restId): array
    {
        $graph = $this->tokens->graphFor($user);
        $summary = $this->read($user, fn (): array => $graph->get('me/messages/'.rawurlencode($restId), [
            '$select' => MessageImporter::SUMMARY_SELECT,
        ]));

        if (! is_string($summary['id'] ?? null) || $summary['id'] === '') {
            throw new ImportFailed('Die Mail hat keine Graph-ID.');
        }

        return [$graph, $summary];
    }

    /**
     * A Graph call of the sidebar. A rejected access token is dropped, the next try renews it.
     *
     * @param  callable(): array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private function read(User $user, callable $call): array
    {
        try {
            return $call();
        } catch (GraphException $e) {
            if ($e->status === 401) {
                $this->tokens->forget($user);
            }

            throw $e;
        }
    }

    /**
     * Lists grouped by space, members and the pre-selection of TriageActions::taskDefaults(),
     * with the acting user's ClickUp connection (E2).
     *
     * @return array<string, mixed>
     */
    private function clickUpState(IntakeItem $item, User $actor, bool $reload): array
    {
        $connectUrl = route('clickup.connect');

        $notConnected = fn (string $message): array => ['state' => UserClickUp::NOT_CONNECTED, 'message' => $message, 'connect_url' => $connectUrl];

        switch ($this->clickUp->unavailableReason($actor)) {
            case UserClickUp::NOT_CONFIGURED:
                return [
                    'state' => UserClickUp::NOT_CONFIGURED,
                    'message' => 'ClickUp ist noch nicht eingerichtet. Ein Admin wählt den Workspace in der App auf der Seite «ClickUp».',
                ];
            case UserClickUp::NOT_CONNECTED:
                return $notConnected('Verbinde dein ClickUp-Konto in der App, um Tasks zu erstellen.');
        }

        try {
            ['lists' => $lists, 'members' => $members] = $this->clickUp->options($actor, $reload);
        } catch (Throwable) {
            // UserClickUp logs and handles a rejected token, the hint is enough here.
            $actor->refresh();

            return $this->clickUp->isConnected($actor)
                ? ['state' => 'unavailable', 'message' => 'Die Listen konnten nicht von ClickUp geladen werden. Bitte neu laden.']
                : $notConnected('Die Verbindung zu ClickUp ist unterbrochen. Bitte ClickUp in der App neu verbinden.');
        }

        return [
            'state' => 'ready',
            'spaces' => self::spaces($lists),
            'members' => collect($members)
                ->map(fn (string $name, int $id): array => ['id' => (string) $id, 'name' => $name])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all(),
            'defaults' => $this->actions->taskDefaults($item, $actor, $lists, $members),
        ];
    }

    /**
     * Labels are "Space / Folder / List" or "Space / List" (ClickUpClient::hierarchy()).
     *
     * @param  array<string, string>  $lists
     * @return list<array{name: string, lists: list<array{id: string, name: string}>}>
     */
    public static function spaces(array $lists): array
    {
        $spaces = [];

        foreach ($lists as $id => $label) {
            $space = Str::before($label, ' / ');
            $spaces[$space][] = ['id' => (string) $id, 'name' => Str::contains($label, ' / ') ? Str::after($label, ' / ') : $label];
        }

        return collect($spaces)
            ->map(fn (array $lists, string $name): array => ['name' => $name, 'lists' => $lists])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private static function isMarked(array $summary): bool
    {
        return OutlookCategories::contains(array_filter((array) ($summary['categories'] ?? []), 'is_string'), OutlookCategories::CLICKUP);
    }

    /**
     * @return array{subject: string|null, from: string, received_at: string|null}
     */
    private static function mailFields(IntakeItem $item): array
    {
        return [
            'subject' => $item->subject,
            'from' => self::address($item->from_name, $item->from_email),
            'received_at' => $item->received_at?->timezone(config('intake.display_timezone'))->format('d.m.Y H:i'),
        ];
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private static function priorities(): array
    {
        return collect(TriageActions::PRIORITIES)
            ->map(fn (string $label, int $value): array => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }

    private static function attachmentDescription(IntakeAttachment $attachment): string
    {
        return match (true) {
            $attachment->type === AttachmentType::Reference => 'Link in der Original-Mail',
            $attachment->error !== null => $attachment->error,
            $attachment->storage_path === null => 'Der Anhang fehlt.',
            default => implode(', ', array_filter([
                Number::fileSize($attachment->size, precision: 1),
                $attachment->uploaded_to_clickup ? 'in ClickUp' : null,
            ])),
        };
    }

    private static function address(?string $name, ?string $email): string
    {
        return match (true) {
            filled($name) && filled($email) && $name !== $email => "{$name} <{$email}>",
            filled($email) => (string) $email,
            filled($name) => (string) $name,
            default => 'Unbekannt',
        };
    }

    private static function httpsUrl(?string $url): ?string
    {
        $url = SafeLinkConverter::safeHref((string) $url);

        return $url !== null && str_starts_with(strtolower($url), 'https://') ? $url : null;
    }
}
