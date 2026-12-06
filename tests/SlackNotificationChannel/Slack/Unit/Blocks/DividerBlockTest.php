<?php

declare(strict_types=1);

namespace Hypervel\Tests\SlackNotificationChannel\Slack\Unit\Blocks;

use Hypervel\Notifications\Slack\BlockKit\Blocks\DividerBlock;
use Hypervel\Tests\TestCase;
use LogicException;

use function str_repeat;

class DividerBlockTest extends TestCase
{
    public function testItIsArrayable(): void
    {
        $block = new DividerBlock;

        $this->assertSame([
            'type' => 'divider',
        ], $block->toArray());
    }

    public function testItCanManuallySpecifyTheBlockIdField(): void
    {
        $block = new DividerBlock;
        $block->id('divider1');

        $this->assertSame([
            'type' => 'divider',
            'block_id' => 'divider1',
        ], $block->toArray());
    }

    public function testZeroBlockIdIsPreserved(): void
    {
        $this->assertSame('0', (new DividerBlock)->id('0')->toArray()['block_id']);
    }

    public function testTheBlockIdFieldCannotExceed255Characters(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Maximum length for the block_id field is 255 characters.');

        $block = new DividerBlock;
        $block->id(str_repeat('a', 256));

        $block->toArray();
    }

    public function testBlockIdUsesTheSlackCharacterLimit(): void
    {
        $id = str_repeat('你', 255);
        $block = new DividerBlock;
        $block->id($id);

        $this->assertSame($id, $block->toArray()['block_id']);
    }
}
