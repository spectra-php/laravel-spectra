<?php

declare(strict_types=1);

namespace Spectra\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spectra\Actions\Conversations\GetConversationDetails;
use Spectra\Data\Responses\ConversationDetailsResponse;
use Spectra\Support\Value;

/**
 * One conversation: each turn's user message and reply, with the
 * conversation's totals, as the dashboard's transcript shows it.
 */
#[Name(value: 'get-conversation')]
#[Description(value: "Get one conversation: each turn's user message and the model's reply, the models used, and the conversation's cost and tokens. Long text is cut at max_chars.")]
#[IsReadOnly]
#[IsIdempotent]
class GetConversationTool extends SpectraTool
{
    /** The most calls a conversation returns. */
    protected const CALL_LIMIT = 200;

    /**
     * Get the tool's inputs.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => $schema->string()->description('The conversation id your app sets, or one from search-requests or get-request.')->required(),
            'max_chars' => $schema->integer()->min(200)->max(50000)->description('The longest text returned in one field; '.self::MAX_CHARS.' by default.'),
        ];
    }

    /**
     * Get the conversation's turns and totals.
     */
    public function handle(Request $request, GetConversationDetails $getConversationDetails): Response|ResponseFactory
    {
        $request->validate([
            'conversation_id' => ['required', 'string', 'max:255'],
            'max_chars' => ['nullable', 'integer', 'min:200', 'max:50000'],
        ]);

        $conversationId = Value::string($request->get('conversation_id'));
        $conversation = $getConversationDetails($conversationId, self::CALL_LIMIT);

        if (! $conversation instanceof ConversationDetailsResponse) {
            return Response::error("No recorded calls belong to the conversation {$conversationId}.");
        }

        if (! $conversation->migrated) {
            return Response::error("Conversations need Spectra's latest migrations. Run `php artisan migrate`.");
        }

        return Response::structured(Value::map($this->truncate([
            ...$conversation->toArray(),
            'total_cost' => $this->cost($conversation->total_cost_in_cents),
        ], Value::int($request->get('max_chars') ?? self::MAX_CHARS))));
    }
}
