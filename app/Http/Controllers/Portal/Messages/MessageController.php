<?php

namespace App\Http\Controllers\Portal\Messages;

use App\Services\Messages\ConversationChanges;
use App\Services\Messages\ConversationHistory;
use App\Services\Messages\SendConversationMessage;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class MessageController
{
    public function __construct(
        private PortalSession $sessions,
        private ConversationHistory $history,
        private ConversationChanges $changes,
        private SendConversationMessage $sendMessage,
    ) {}

    public function contacts(Request $request): JsonResponse
    {
        return response()->json($this->history->contacts($this->sessions->currentActor($request), fn () => $request->validate(['q' => ['sometimes', 'required', 'string', 'max:150']])));
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->history->index($this->sessions->currentActor($request), fn () => $request->validate(['archived' => ['sometimes', 'boolean'], 'q' => ['sometimes', 'required', 'string', 'max:150']])));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request): JsonResponse {
            [$id, $created] = $this->changes->createDirect($actor, fn () => (int) $request->validate(['recipient_id' => ['required', 'integer', 'min:1']])['recipient_id']);

            return response()->json(['id' => $id], $created ? 201 : 200);
        });
    }

    public function messages(Request $request, int $conversation): JsonResponse
    {
        return response()->json($this->history->messages($this->sessions->currentActor($request), $conversation, fn () => $request->validate(['after' => ['sometimes', 'required', 'integer', 'min:0']])['after'] ?? null));
    }

    public function showMessage(Request $request, int $conversation, int $message): JsonResponse
    {
        return response()->json($this->history->showMessage($this->sessions->currentActor($request), $conversation, $message));
    }

    public function openReference(Request $request, int $conversation, int $message): JsonResponse
    {
        return response()->json($this->history->openReference($this->sessions->currentActor($request), $conversation, $message));
    }

    public function media(Request $request, int $conversation): JsonResponse
    {
        return response()->json($this->history->media($this->sessions->currentActor($request), $conversation));
    }

    public function send(Request $request, int $conversation): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $conversation): JsonResponse {
            [$id, $created] = $this->sendMessage->sendAsActor($actor, $conversation, fn () => $this->validateMessage($request));

            return response()->json(['id' => $id], $created ? 201 : 200);
        });
    }

    public function attachment(Request $request, int $conversation, int $message): Response
    {
        [$bytes, $filename] = $this->history->attachment($this->sessions->currentActor($request), $conversation, $message);

        return response($bytes, 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $filename, 'attachment')]);
    }

    public function advanceReadCheckpoint(Request $request, int $conversation): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->changes->advanceReadCheckpoint($actor, $conversation, fn () => $request->validate(['message_id' => ['required', 'integer', 'min:1']])['message_id']));

        return response()->noContent();
    }

    public function preferences(Request $request, int $conversation): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->changes->updatePreferences($actor, $conversation, fn () => $request->validate(['archived' => ['sometimes', 'required', 'boolean'], 'muted' => ['sometimes', 'required', 'boolean']])));

        return response()->noContent();
    }

    private function validateMessage(Request $request): array
    {
        $rules = ['client_send_id' => ['required', 'uuid'], 'body' => ['required_without:attachment', 'nullable', 'string', 'max:10000'],
            'attachment' => ['sometimes', 'required', 'file', 'max:20480', 'mimes:jpg,jpeg,png,webp,pdf,txt,doc,docx,xls,xlsx,mp4,mov,mp3,wav,ogg,webm'],
            'reference' => ['sometimes', 'required', 'array:type,id', 'prohibits:attachment'],
            'reference.type' => ['required_with:reference', 'in:support_ticket,creative_application'],
            'reference.id' => ['required_with:reference', 'integer', 'min:1']];
        if (array_diff_key($request->all(), array_flip(['client_send_id', 'body', 'attachment', 'reference'])) !== []) {
            throw ValidationException::withMessages(['message' => 'Send only supported message fields.']);
        }

        return $request->validate($rules);
    }
}
