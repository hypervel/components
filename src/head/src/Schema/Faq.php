<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Head\SchemaType;

use function array_map;

#[SchemaType('FAQPage')]
class Faq extends SchemaObject
{
    /** @var array<int, array<string, mixed>> */
    protected array $questions = [];

    /**
     * Append a question and its accepted answer.
     *
     * @param SchemaObject|string $answer the answer text, or an Answer schema object carrying its own properties
     * @param array<string, mixed> $attributes additional Question properties, such as url, datePublished, or answerCount
     */
    public function question(string $name, string|SchemaObject $answer, array $attributes = []): static
    {
        // Snapshot now so later changes to a passed Answer object don't leak into already-added questions.
        $question = [
            '@type' => 'Question',
            'name' => $name,
            'acceptedAnswer' => $answer instanceof SchemaObject ? $answer->toArray() : [
                '@type' => 'Answer',
                'text' => $answer,
            ],
            ...array_map($this->coerce(...), $attributes),
        ];

        // Appending while the properties share the list would copy it, so release it first. Questions are plain data and skip set().
        $this->properties['mainEntity'] = null;
        $this->questions[] = $question;
        $this->properties['mainEntity'] = $this->questions;

        return $this;
    }

    /**
     * Append questions and their answers.
     *
     * @param array<int|string, SchemaObject|string> $questions questions keyed to their answers
     */
    public function questions(array $questions): static
    {
        foreach ($questions as $name => $answer) {
            $this->question((string) $name, $answer);
        }

        return $this;
    }
}
