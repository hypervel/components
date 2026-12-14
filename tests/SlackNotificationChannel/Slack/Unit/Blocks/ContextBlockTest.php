<?php

declare(strict_types=1);

namespace Hypervel\Tests\SlackNotificationChannel\Slack\Unit\Blocks;

use Hypervel\Notifications\Slack\BlockKit\Blocks\ContextBlock;
use Hypervel\Tests\TestCase;
use LogicException;

use function str_repeat;

class ContextBlockTest extends TestCase
{
    public function testItIsArrayable(): void
    {
        $block = new ContextBlock;
        $block->text('Location: 123 Main Street, New York, NY 10010');

        $this->assertSame([
            'type' => 'context',
            'elements' => [
                [
                    'type' => 'plain_text',
                    'text' => 'Location: 123 Main Street, New York, NY 10010',
                ],
            ],
        ], $block->toArray());
    }

    public function testItRequiresAtLeastOneElement(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('There must be at least one element in each context block.');

        $block = new ContextBlock;
        $block->toArray();
    }

    public function testItDoesNotAllowMoreThanTenElements(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('There is a maximum of 10 elements in each context block.');

        $block = new ContextBlock;
        for ($i = 0; $i < 11; ++$i) {
            $block->text('Location: 123 Main Street, New York, NY 10010');
        }

        $block->toArray();
    }

    public function testItCanManuallySpecifyTheBlockIdField(): void
    {
        $block = new ContextBlock;
        $block->text('Location: 123 Main Street, New York, NY 10010');
        $block->id('actions1');

        $this->assertSame([
            'type' => 'context',
            'elements' => [
                [
                    'type' => 'plain_text',
                    'text' => 'Location: 123 Main Street, New York, NY 10010',
                ],
            ],
            'block_id' => 'actions1',
        ], $block->toArray());
    }

    public function testZeroBlockIdIsPreserved(): void
    {
        $block = new ContextBlock;
        $block->text('Content');
        $block->id('0');

        $this->assertSame('0', $block->toArray()['block_id']);
    }

    public function testTheBlockIdFieldCannotExceed255Characters(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Maximum length for the block_id field is 255 characters.');

        $block = new ContextBlock;
        $block->text('Location: 123 Main Street, New York, NY 10010');
        $block->id(str_repeat('a', 256));

        $block->toArray();
    }

    public function testBlockIdUsesTheSlackCharacterLimit(): void
    {
        $id = str_repeat('你', 255);
        $block = new ContextBlock;
        $block->text('Location');
        $block->id($id);

        $this->assertSame($id, $block->toArray()['block_id']);
    }

    public function testItCanAddImageBlocks(): void
    {
        $block = new ContextBlock;
        $block->image('https://image.freepik.com/free-photo/red-drawing-pin_1156-445.jpg')->alt('images');
        $block->image('http://placekitten.com/500/500', 'An incredibly cute kitten.');

        $this->assertSame([
            'type' => 'context',
            'elements' => [
                [
                    'type' => 'image',
                    'image_url' => 'https://image.freepik.com/free-photo/red-drawing-pin_1156-445.jpg',
                    'alt_text' => 'images',
                ],
                [
                    'type' => 'image',
                    'image_url' => 'http://placekitten.com/500/500',
                    'alt_text' => 'An incredibly cute kitten.',
                ],
            ],
        ], $block->toArray());
    }

    public function testItCanAddTextBlocks(): void
    {
        $block = new ContextBlock;
        $block->text('Location: 123 Main Street, New York, NY 10010');
        $block->text('Description: **Bring your dog!**')->markdown();

        $this->assertSame([
            'type' => 'context',
            'elements' => [
                [
                    'type' => 'plain_text',
                    'text' => 'Location: 123 Main Street, New York, NY 10010',
                ],
                [
                    'type' => 'mrkdwn',
                    'text' => 'Description: **Bring your dog!**',
                ],
            ],
        ], $block->toArray());
    }
}
