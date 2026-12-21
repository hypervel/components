<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Unit\Gateway\OpenResponses;

use Hypervel\Ai\Gateway\OpenResponses\OpenResponsesGateway;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;

/**
 * Build a message containing the given text parts.
 */
function responsesMessage(string ...$texts): array
{
    return [
        'type' => 'message',
        'status' => 'completed',
        'role' => 'assistant',
        'content' => array_map(fn (string $text): array => ['type' => 'output_text', 'text' => $text, 'annotations' => []], $texts),
    ];
}

class ParsesTextResponsesTest extends TestCase
{
    use VerifiesDoubles;

    protected OpenResponsesGateway $parser;

    /**
     * Create a parser that exposes the response fields under test.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new class(Double::for(Dispatcher::class)->strict()) extends OpenResponsesGateway {
            public function extractText(array $output): string
            {
                return parent::extractText($output);
            }

            public function extractFinishReason(array $data): FinishReason
            {
                return parent::extractFinishReason($data);
            }
        };
    }

    public function testTextIsReadFromASingleMessage(): void
    {
        $this->assertSame('Hello', $this->parser->extractText([responsesMessage('Hello')]));
    }

    public function testTextIsCollectedInOrderAcrossEveryMessageAndOutputTextPart(): void
    {
        $output = [
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [['type' => 'summary_text', 'text' => 'Thinking']]],
            responsesMessage('First', ' part'),
            ['type' => 'web_search_call', 'id' => 'ws_1', 'status' => 'completed'],
            responsesMessage(' second'),
        ];

        $this->assertSame('First part second', $this->parser->extractText($output));
    }

    public function testTextSurvivesTrailingFunctionCallsAndExtensionItems(): void
    {
        $output = [
            responsesMessage('Let me check.'),
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{}', 'status' => 'completed'],
            ['type' => 'acme:trace', 'id' => 'tr_1', 'content' => [['type' => 'output_text', 'text' => 'not model text']]],
        ];

        $this->assertSame('Let me check.', $this->parser->extractText($output));
    }

    public function testRefusalsAndOtherNonTextPartsAreNotReportedAsText(): void
    {
        $output = [[
            'type' => 'message',
            'content' => [
                ['type' => 'refusal', 'refusal' => 'No.'],
                ['type' => 'output_text', 'text' => 'Yes'],
            ],
        ]];

        $this->assertSame('Yes', $this->parser->extractText($output));
    }

    public function testTextIsEmptyWithoutAnyMessage(): void
    {
        $this->assertSame('', $this->parser->extractText([]));
        $this->assertSame('', $this->parser->extractText([['type' => 'function_call', 'name' => 'x', 'arguments' => '{}']]));
    }

    #[DataProvider('finishReasonCases')]
    public function testTheFinishReasonIgnoresTrailingExtensionItems(array $output, FinishReason $expected): void
    {
        $this->assertSame($expected, $this->parser->extractFinishReason(['status' => 'completed', 'output' => $output]));
    }

    /**
     * Provide output sequences and their finish reasons.
     */
    public static function finishReasonCases(): array
    {
        return [
            'message then extension' => [[responsesMessage('Hi'), ['type' => 'acme:usage', 'status' => 'in_progress']], FinishReason::Stop],
            'function call then extension' => [[
                ['type' => 'function_call', 'status' => 'completed', 'name' => 'x', 'arguments' => '{}'],
                ['type' => 'acme:trace'],
            ], FinishReason::ToolCalls],
            'message without extension' => [[responsesMessage('Hi')], FinishReason::Stop],
            'only extension items' => [[['type' => 'acme:trace']], FinishReason::Unknown],
        ];
    }

    #[DataProvider('trailingReasoningFinishReasonCases')]
    public function testTheFinishReasonIgnoresTrailingReasoningItems(array $output, FinishReason $expected): void
    {
        $this->assertSame($expected, $this->parser->extractFinishReason(['status' => 'completed', 'output' => $output]));
    }

    /**
     * Provide output sequences with trailing reasoning items and their finish reasons.
     */
    public static function trailingReasoningFinishReasonCases(): array
    {
        return [
            'function call then reasoning' => [[
                ['type' => 'function_call', 'status' => 'completed', 'name' => 'x', 'arguments' => '{}'],
                ['type' => 'reasoning', 'status' => 'completed', 'summary' => []],
            ], FinishReason::ToolCalls],
            'function call, extension, then reasoning' => [[
                ['type' => 'reasoning', 'status' => 'completed', 'summary' => []],
                ['type' => 'function_call', 'status' => 'completed', 'name' => 'x', 'arguments' => '{}'],
                ['type' => 'acme:shell', 'status' => 'completed'],
                ['type' => 'reasoning', 'status' => 'completed', 'summary' => []],
            ], FinishReason::ToolCalls],
            'message then reasoning' => [[responsesMessage('Hi'), ['type' => 'reasoning', 'status' => 'completed', 'summary' => []]], FinishReason::Stop],
        ];
    }

    public function testTheFinishReasonReportsToolCallsWhenAMessageFollowsAFunctionCall(): void
    {
        $output = [
            ['type' => 'function_call', 'status' => 'completed', 'name' => 'x', 'arguments' => '{}'],
            responsesMessage('Let me check.'),
        ];

        $this->assertSame(FinishReason::ToolCalls, $this->parser->extractFinishReason(['status' => 'completed', 'output' => $output]));
    }
}
