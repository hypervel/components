<?php

declare(strict_types=1);

namespace Hypervel\Tests\SlackNotificationChannel\Slack\Unit\Blocks;

use Hypervel\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Hypervel\Notifications\Slack\BlockKit\Elements\ImageElement;
use Hypervel\Tests\TestCase;
use LogicException;

use function str_repeat;

class SectionBlockTest extends TestCase
{
    public function testItIsArrayable(): void
    {
        $block = new SectionBlock;
        $block->text('Location: 123 Main Street, New York, NY 10010');

        $this->assertSame([
            'type' => 'section',
            'text' => [
                'type' => 'plain_text',
                'text' => 'Location: 123 Main Street, New York, NY 10010',
            ],
        ], $block->toArray());
    }

    public function testItThrowsAnExceptionWhenNoTextOrFieldWasProvided(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('A section requires at least one field, or the text to be set.');

        $block = new SectionBlock;

        $block->toArray();
    }

    public function testTheTextHasAMinimumLengthOfOneCharacter(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Text must be at least 1 character(s) long.');

        $block = new SectionBlock;
        $block->text('');

        $block->toArray();
    }

    public function testTheTextCannotExceed3000Characters(): void
    {
        $block = new SectionBlock;
        $block->text(str_repeat('a', 3001));

        $this->assertSame([
            'type' => 'section',
            'text' => [
                'type' => 'plain_text',
                'text' => str_repeat('a', 2997) . '...',
            ],
        ], $block->toArray());
    }

    public function testTheTextCanBeCustomized(): void
    {
        $block = new SectionBlock;
        $block->text('Location: 123 Main Street, New York, NY 10010')->markdown();

        $this->assertSame([
            'type' => 'section',
            'text' => [
                'type' => 'mrkdwn',
                'text' => 'Location: 123 Main Street, New York, NY 10010',
            ],
        ], $block->toArray());
    }

    public function testItDoesNotAllowMoreThanTenFields(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('There is a maximum of 10 fields in each section block.');

        $block = new SectionBlock;
        for ($i = 0; $i < 11; ++$i) {
            $block->field('Location: 123 Main Street, New York, NY 10010');
        }

        $block->toArray();
    }

    public function testAFieldCannotExceed2000Characters(): void
    {
        $block = new SectionBlock;
        $block->field(str_repeat('a', 2001));

        $this->assertSame([
            'type' => 'section',
            'fields' => [
                [
                    'type' => 'plain_text',
                    'text' => str_repeat('a', 1997) . '...',
                ],
            ],
        ], $block->toArray());
    }

    public function testAFieldCanBeCustomized(): void
    {
        $block = new SectionBlock;
        $block->field('Location: 123 Main Street, New York, NY 10010')->markdown();

        $this->assertSame([
            'type' => 'section',
            'fields' => [
                [
                    'type' => 'mrkdwn',
                    'text' => 'Location: 123 Main Street, New York, NY 10010',
                ],
            ],
        ], $block->toArray());
    }

    public function testItCanManuallySpecifyTheBlockIdField(): void
    {
        $block = new SectionBlock;
        $block->text('Location: 123 Main Street, New York, NY 10010');
        $block->id('section1');

        $this->assertSame([
            'type' => 'section',
            'text' => [
                'type' => 'plain_text',
                'text' => 'Location: 123 Main Street, New York, NY 10010',
            ],
            'block_id' => 'section1',
        ], $block->toArray());
    }

    public function testZeroBlockIdIsPreservedAndEmptyFieldsRemainOmitted(): void
    {
        $block = new SectionBlock;
        $block->text('Content');
        $block->id('0');

        $this->assertSame('0', $block->toArray()['block_id']);
        $this->assertArrayNotHasKey('fields', $block->toArray());
    }

    public function testTheBlockIdFieldCannotExceed255Characters(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Maximum length for the block_id field is 255 characters.');

        $block = new SectionBlock;
        $block->text('Location: 123 Main Street, New York, NY 10010');
        $block->id(str_repeat('a', 256));

        $block->toArray();
    }

    public function testBlockIdUsesTheSlackCharacterLimit(): void
    {
        $id = str_repeat('你', 255);
        $block = new SectionBlock;
        $block->text('Location');
        $block->id($id);

        $this->assertSame($id, $block->toArray()['block_id']);
    }

    public function testItCanSpecifyAnAccessoryElement(): void
    {
        $block = new SectionBlock;
        $block->text('Location: 123 Main Street, New York, NY 10010');
        $block->accessory(new ImageElement('https://example.com/image.png', 'Image'));

        $this->assertSame([
            'type' => 'section',
            'text' => [
                'type' => 'plain_text',
                'text' => 'Location: 123 Main Street, New York, NY 10010',
            ],
            'accessory' => [
                'type' => 'image',
                'image_url' => 'https://example.com/image.png',
                'alt_text' => 'Image',
            ],
        ], $block->toArray());
    }
}
