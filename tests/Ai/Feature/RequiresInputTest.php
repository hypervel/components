<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature;

use Hypervel\Ai\AgentUserInteraction\AgentUserInteraction;
use Hypervel\Ai\Approvals\Decision;
use Hypervel\Ai\Approvals\Decisions;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\ConversationStore;
use Hypervel\Ai\Exceptions\ApprovalMismatchException;
use Hypervel\Ai\Exceptions\InvalidToolInputException;
use Hypervel\Ai\Models\ConversationMessage;
use Hypervel\Ai\Responses\AgentResponse;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Streaming\Events\ToolResult as ToolResultEvent;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\Fixtures\Agents\AskingAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\RememberingAskingAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\TripPlanner;
use Hypervel\Tests\Ai\Fixtures\Tools\ChoiceTool;
use Hypervel\Tests\Ai\TestCase;
use Hypervel\Validation\ValidationException;

use function array_keys;
use function json_encode;

class RequiresInputTest extends TestCase
{
    use RefreshDatabase;

    protected const array CHOICE = ['question' => 'Which plan?', 'options' => ['Basic', 'Pro']];

    protected const array QUESTION = [
        'question' => 'What do you want to do in Lisbon?',
        'options' => ['Food tours', 'Museums', 'Beaches', 'Nightlife'],
        'multiple' => true,
    ];

    /**
     * Keep conversation titles from making model requests.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('ai.conversations.generate_title', false);
    }

    public function testACallMissingTheValuesAToolNeedsPausesCarryingItsSchema(): void
    {
        $pending = $this->pause('ChoiceTool', self::CHOICE)->pendingApprovals->sole();

        $this->assertTrue($pending->requiresInput());
        $this->assertSame(['Basic', 'Pro'], $pending->inputSchema['properties']['answer']['enum']);
        $this->assertSame(self::CHOICE, $pending->arguments);
    }

    public function testACallAlreadyCarryingTheValuesRunsWithoutARoundTrip(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->toolCall('SilentGeolocationTool', ['latitude' => '48.85']))
            ->push($this->text('Got it.'))]);

        $response = (new AskingAgent)->prompt('Where am I?', provider: 'anthropic');

        $this->assertFalse($response->hasPendingApprovals());
        $this->assertSame('at: 48.85', $response->toolResults->sole()->result);
    }

    public function testAValueTheModelSetsForAKeyOnlyTheCallerMaySupplyNeverReachesTheTool(): void
    {
        $paused = $this->pause('ChoiceTool', [...self::CHOICE, 'answer' => 'Pro'], 'Good choice.');

        $this->assertEmpty($paused->toolResults);
        $this->assertTrue($paused->pendingApprovals->sole()->requiresInput());
        $this->assertSame(self::CHOICE, $paused->pendingApprovals->sole()->arguments);
        $this->assertSame(self::CHOICE, $this->app->make(ConversationStore::class)->pendingApprovalsFor($paused->conversationId)[0]->arguments);

        $resumed = $this->resume($paused, Decision::submit(['answer' => 'Basic']));

        $this->assertSame('chose: Basic', $resumed->toolResults->firstWhere('id', 'toolu_1')->result);
    }

    public function testAnInvalidSubmissionRendersThePauseAgainForJsonClients(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE);

        $exception = $this->refusal(fn () => $this->resume($paused, Decision::submit(['answer' => 'Gold'])));
        $json = $exception->render(Request::create('/', 'POST', server: ['HTTP_ACCEPT' => 'application/json']));

        $this->assertSame(422, $json->getStatusCode());
        $this->assertSame(['toolu_1.answer' => ['The selected answer is invalid.']], $json->getData(true)['errors']);
        $this->assertSame(['Basic', 'Pro'], $json->getData(true)['approvals'][0]['input_schema']['properties']['answer']['enum']);
        $this->assertNull($exception->render(Request::create('/', 'POST')));
    }

    public function testAnInvalidSubmissionInABatchRendersEveryPauseTheRetryMustAnswer(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            ...$this->toolCall('ChoiceTool', []),
            'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'ChoiceTool', 'input' => self::CHOICE],
                ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'ChoiceTool', 'input' => ['question' => 'Which color?', 'options' => ['Red', 'Blue']]],
            ],
        ])]);

        $paused = (new RememberingAskingAgent)->forUser((object) ['id' => 1])->prompt('Ask me two things.', provider: 'anthropic');

        $exception = $this->refusal(fn () => $this->resume($paused, Decisions::from([
            'toolu_1' => Decision::submit(['answer' => 'Pro']),
            'toolu_2' => Decision::submit(['answer' => 'Green']),
        ])));

        $this->assertSame(['toolu_2.answer'], array_keys($exception->errors()));
        $this->assertSame(['toolu_1', 'toolu_2'], $exception->pendingApprovals->pluck('id')->all());
    }

    public function testANullValueCountsAsMissing(): void
    {
        $paused = $this->pause('SilentGeolocationTool', ['latitude' => null]);

        $this->assertTrue($paused->pendingApprovals->sole()->requiresInput());
    }

    public function testASubmissionChangesOnlyTheKeysItNamesLeavingTheRestOfTheCallIntact(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE, 'Good choice.');

        $result = $this->resume($paused, Decision::submit(['answer' => 'Pro']))->toolResults->firstWhere('id', 'toolu_1');

        $this->assertSame('chose: Pro', $result->result);
        $this->assertSame([...self::CHOICE, 'answer' => 'Pro'], $result->arguments);
    }

    public function testASubmissionIgnoresKeysTheToolDidNotAskFor(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE, 'Good choice.');

        $resumed = $this->resume($paused, Decision::submit(['answer' => 'Pro', 'question' => 'Injected']));

        $this->assertSame('Which plan?', $resumed->toolResults->firstWhere('id', 'toolu_1')->arguments['question']);
    }

    public function testTheDataAToolReturnsReachesTheClientButNeverTheModel(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->toolCall('ReceiptTool', ['total' => '$41.00']))
            ->push($this->text('Thanks.'))]);

        $response = (new AskingAgent)->prompt('Show my receipt.', provider: 'anthropic');

        $this->assertSame(['total' => '$41.00'], $response->toolResults->sole()->data);

        $sent = collect(Http::recorded())->last()[0]->data();
        $toolResult = json_encode(collect($sent['messages'])->pluck('content')->flatten(1)->firstWhere('type', 'tool_result'));

        $this->assertStringContainsString('Total: $41.00', $toolResult);
        $this->assertStringNotContainsString('"total"', $toolResult);
    }

    public function testAPauseWaitingOnValuesRefusesABareApproval(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The answer field is required.');

        $this->resume($paused, Decision::approve());
    }

    public function testAPauseWaitingOnValuesRefusesAWildcardApproval(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The answer field is required.');

        $this->resume($paused, Decision::approveAll());
    }

    public function testAPauseWaitingOnValuesRefusesASubmissionThatSkipsOne(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The answer field is required.');

        $this->resume($paused, Decision::submit(['note' => 'later']));
    }

    public function testASubmissionOutsideTheSchemaIsRefusedBeforeTheToolRunsAndThePauseStaysOpen(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE, 'Good choice.');

        $this->refusal(fn () => $this->resume($paused, Decision::submit(['answer' => 'Gold'])));

        Http::assertSentCount(1);

        $resumed = $this->resume($paused, Decision::submit(['answer' => 'Pro']));

        $this->assertSame('chose: Pro', $resumed->toolResults->firstWhere('id', 'toolu_1')->result);
    }

    public function testASubmittedNullCountsAsMissing(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The answer field is required.');

        $this->resume($paused, Decision::submit(['answer' => null]));
    }

    public function testAnEditIsHeldToTheSameInputSchemaAsASubmission(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The selected answer is invalid.');

        $this->resume($paused, Decision::edit([...self::CHOICE, 'answer' => 'Gold']));
    }

    public function testAnEditIsHeldToTheInputSchemaWhenThePauseOnlyWaitsOnApproval(): void
    {
        $paused = $this->pause('GuardedGeolocationTool', ['latitude' => '48.85'], 'Got it.');

        $exception = $this->refusal(fn () => $this->resume($paused, Decision::edit([])));

        $this->assertSame(['toolu_1.latitude' => ['The latitude field is required.']], $exception->errors());
        $this->assertTrue(ConversationMessage::findOrFail($paused->assistantMessageId)->canResumeApprovals());

        $resumed = $this->resume($paused, Decision::edit(['latitude' => '51.50']));

        $this->assertSame('at: 51.50', $resumed->toolResults->sole()->result);
    }

    public function testAStreamedResumeRefusesAnInvalidSubmissionBeforeTheStreamStarts(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The selected answer is invalid.');

        (new RememberingAskingAgent)
            ->continue($paused->conversationId, (object) ['id' => 1])
            ->stream(Decisions::from(['toolu_1' => Decision::submit(['answer' => 'Gold'])]), provider: 'anthropic');
    }

    public function testAPauseWaitingOnValuesMayStillBeRejected(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE, 'No problem.');

        $resumed = $this->resume($paused, Decision::rejectAll('Cancelled.'));

        $this->assertSame('Cancelled.', $resumed->toolResults->sole()->result);
    }

    public function testAnApprovableToolMayDescribeItsApprovalWithDataWithoutWaitingOnValues(): void
    {
        $paused = $this->pause('DescribedApprovalTool', [], 'Done.');
        $pending = $paused->pendingApprovals->sole();

        $this->assertSame('Deletes the account.', $pending->reason);
        $this->assertSame(['scope' => 'account:delete'], $pending->data);
        $this->assertFalse($pending->requiresInput());

        $resumed = $this->resume($paused, Decision::approve());

        $this->assertSame('deleted', $resumed->toolResults->sole()->result);
    }

    public function testAPauseWaitingOnlyOnApprovalRefusesSubmittedValues(): void
    {
        $paused = $this->pause('DescribedApprovalTool', []);

        $this->expectException(ApprovalMismatchException::class);
        $this->expectExceptionMessage('Values may only be submitted to a pause waiting on input.');

        $this->resume($paused, Decision::submit(['confirm' => true]));
    }

    public function testAnAgUiRejectionCarryingAReasonRejectsAPauseWaitingOnlyOnApproval(): void
    {
        $paused = $this->pause('DescribedApprovalTool', [], 'Okay, I will not.');

        $resumed = $this->resume($paused, AgentUserInteraction::decisionsFrom([
            ['interruptId' => 'toolu_1', 'status' => 'resolved', 'payload' => ['approved' => false, 'reason' => 'Not today.']],
        ]));

        $this->assertTrue($resumed->toolResults->sole()->denied);
    }

    public function testAToolThatNeedsBothValuesAndApprovalAsksForApprovalOnceItHasThem(): void
    {
        $paused = $this->pause('GuardedGeolocationTool', ['latitude' => '48.85'], 'Got it.');

        $this->assertFalse($paused->pendingApprovals->sole()->requiresInput());
        $this->assertSame('Uses your location.', $paused->pendingApprovals->sole()->reason);

        $resumed = $this->resume($paused, Decision::approve());

        $this->assertSame('at: 48.85', $resumed->toolResults->sole()->result);
    }

    public function testAToolThatNeedsBothValuesAndApprovalAsksForTheValuesFirst(): void
    {
        $pending = $this->pause('GuardedGeolocationTool', [])->pendingApprovals->sole();

        $this->assertTrue($pending->requiresInput());
        $this->assertSame('Uses your location.', $pending->reason);
    }

    public function testAStreamedToolResultEventCarriesTheDataTheToolReturned(): void
    {
        AskingAgent::fake([
            new ToolCall('call_1', 'ReceiptTool', ['total' => '$41.00']),
            'Thanks.',
        ]);

        $response = (new AskingAgent)->stream('Show my receipt.');
        $response->each(fn (): true => true);

        $event = collect($response->events)->first(fn (object $event): bool => $event instanceof ToolResultEvent);

        $this->assertSame(['total' => '$41.00'], $event->toArray()['data']);
        $this->assertSame('Total: $41.00', $event->toArray()['result']);
    }

    public function testTheModelAsksAndTheUserPicksSeveralOptionsAndTypesOneOfTheirOwn(): void
    {
        $paused = $this->pause('AskUser', self::QUESTION, 'Here is a 3-day plan...', new TripPlanner);

        $this->assertTrue($paused->pendingApprovals->sole()->requiresInput());

        $result = $this->resume($paused, Decision::submit(['answers' => ['Food tours', 'Fado night']]), new TripPlanner)
            ->toolResults->firstWhere('id', 'toolu_1');

        $this->assertSame('The user answered: Food tours, Fado night. Typed by the user: Fado night', $result->result);
        $this->assertSame(['Fado night'], $result->data['typed']);
    }

    public function testAnAnswerWithoutTheAnswersKeyIsRefusedBeforeTheToolRuns(): void
    {
        $paused = $this->pause('AskUser', self::QUESTION, agent: new TripPlanner);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The answers field is required.');

        $this->resume($paused, Decision::approve(), new TripPlanner);
    }

    public function testTheUserMayRewriteTheQuestionAndOptionsAlongWithTheAnswer(): void
    {
        $paused = $this->pause('AskUser', self::QUESTION, 'Here is a 3-day plan...', new TripPlanner);

        $resumed = $this->resume($paused, Decision::edit([
            'question' => 'What do you want to do in Porto?',
            'options' => ['Wine cellars', 'River cruise'],
            'multiple' => false,
            'answers' => ['Wine cellars'],
        ]), new TripPlanner);

        $this->assertSame('The user answered: Wine cellars', $resumed->toolResults->firstWhere('id', 'toolu_1')->result);
    }

    public function testAnEditIsHeldToTheInputSchemaOfItsEditedArguments(): void
    {
        $paused = $this->pause('AskUser', self::QUESTION, agent: new TripPlanner);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The answers field must not have more than 1 items.');

        $this->resume($paused, Decision::edit([
            'question' => 'What do you want to do in Porto?',
            'options' => ['Wine cellars', 'River cruise'],
            'multiple' => false,
            'answers' => ['Wine cellars', 'River cruise'],
        ]), new TripPlanner);
    }

    public function testAResumeAsksTheToolForItsInputOnlyWhileValidatingTheSubmission(): void
    {
        $paused = $this->pause('ChoiceTool', self::CHOICE, 'Good choice.');

        ChoiceTool::$inputRequests = 0;

        $this->resume($paused, Decision::submit(['answer' => 'Pro']));

        $this->assertSame(3, ChoiceTool::$inputRequests);
    }

    /**
     * Prompt a remembering agent whose model calls the given tool, then replies with the text once resumed.
     */
    protected function pause(string $tool, array $input, ?string $reply = null, Agent $agent = new RememberingAskingAgent): AgentResponse
    {
        $responses = Http::sequence()->push($this->toolCall($tool, $input));

        if ($reply !== null) {
            $responses->push($this->text($reply));
        }

        Http::fake(['api.anthropic.com/*' => $responses]);

        return $agent->forUser((object) ['id' => 1])->prompt('Ask me something.', provider: 'anthropic');
    }

    /**
     * Resume the paused conversation, answering its only call when given a single decision.
     */
    protected function resume(AgentResponse $paused, Decision|Decisions $decision, Agent $agent = new RememberingAskingAgent): AgentResponse
    {
        return $agent
            ->continue($paused->conversationId, (object) ['id' => 1])
            ->prompt($decision instanceof Decision ? Decisions::from(['toolu_1' => $decision]) : $decision, provider: 'anthropic');
    }

    /**
     * Get the exception that refuses the submission.
     */
    protected function refusal(callable $callback): InvalidToolInputException
    {
        try {
            $callback();
        } catch (InvalidToolInputException $exception) {
            return $exception;
        }

        $this->fail('The submission should have been refused.');
    }

    /**
     * Get a model response that calls the given tool.
     */
    protected function toolCall(string $tool, array $input): array
    {
        return [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-4-6',
            'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $tool, 'input' => $input]],
            'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }

    /**
     * Get a model response that ends the turn with text.
     */
    protected function text(string $text): array
    {
        return [
            'id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-4-6',
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }
}
