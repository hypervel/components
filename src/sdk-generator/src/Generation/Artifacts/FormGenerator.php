<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use Hypervel\Data\Data;
use Hypervel\Data\Optional;
use Hypervel\Saloon\Data\MultipartValue;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\FormClass;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\PhpType;
use Hypervel\SdkGenerator\OpenApi\Model\BodyEncoder;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledForm;
use Hypervel\SdkGenerator\OpenApi\Model\FormField;
use Hypervel\SdkGenerator\OpenApi\Model\ValueCodec;
use Hypervel\SdkGenerator\Rendering\Description;
use Hypervel\SdkGenerator\Rendering\Imports;
use Hypervel\SdkGenerator\Rendering\MethodParameters;
use Hypervel\SdkGenerator\Rendering\RackFormRenderer;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use Hypervel\Support\Json;
use InvalidArgumentException;
use Nette\PhpGenerator\Helpers;
use Nette\PhpGenerator\Literal;
use Nette\PhpGenerator\PhpNamespace;
use Psr\Http\Message\StreamInterface;
use SensitiveParameter;

use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_map;
use function array_pop;
use function array_values;
use function count;
use function end;
use function implode;
use function in_array;
use function str_replace;

class FormGenerator
{
    /** @var array<string, true> */
    private array $helpers = [];

    /** @var array<string, true> */
    private array $parameterHelpers = [];

    /**
     * Render form values using the same PHP types and wire conversions as JSON inputs.
     */
    public function __construct(private readonly GenerationContext $context)
    {
    }

    /**
     * Return wire helpers required by the generated forms.
     *
     * @return list<string>
     */
    public function helpers(): array
    {
        return array_keys($this->helpers);
    }

    /**
     * Return shared encoding helpers required by the generated forms.
     *
     * @return list<string>
     */
    public function parameterHelpers(): array
    {
        return array_keys($this->parameterHelpers);
    }

    /**
     * Generate mutable form inputs without routing them through Data presentation methods.
     */
    public function generate(FormClass $form): GeneratedType
    {
        $namespace = new PhpNamespace(Helpers::extractNamespace($form->className));
        $namespace->addUse(Data::class);
        $class = $namespace->addClass(Helpers::extractShortName($form->className))->setExtends(Data::class);
        $multipart = $form->body->encoder === BodyEncoder::Multipart;
        /** @var CompiledForm $shape A form class is declared for a body with a form. */
        $shape = $form->body->form;
        $constructor = $class->addMethod('__construct')->addComment('Create the form input.');

        foreach ([$form->documentation->description, $form->documentation->presence, $form->documentation->deprecated ? '@deprecated' : null] as $comment) {
            if ($comment !== null) {
                $class->addComment($comment);
            }
        }

        $used = array_fill_keys(array_values($form->properties), true);
        $headerProperties = [];

        foreach ($form->properties as $name => $property) {
            $field = $shape->fields[$name];
            $required = in_array((string) $name, $shape->required, true);
            $type = $this->fieldType($field, $multipart);

            if (! $required) {
                $type = PhpType::union($type, new PhpType(Optional::class));
            }

            $parameter = $constructor->addPromotedParameter($property)->setPublic()->setType($type->signature($namespace));

            if (! $required) {
                $parameter->setDefaultValue(new Literal('new ' . Imports::add($namespace, Optional::class)));
            }

            $documentation = $form->fieldDocumentation[$name];
            $documentType = $type->document($namespace);

            if ($documentation->description !== null || $type->doc !== (new PhpType($type->native))->doc) {
                $constructor->addComment('@param ' . $documentType . ' $' . $property . ($documentation->description === null ? '' : ' ' . $documentation->description));
            }

            if ($documentation->deprecated) {
                $parameter->addComment('@deprecated');
            }

            if (in_array((string) $name, $form->sensitive, true)) {
                $namespace->addUse(SensitiveParameter::class);
                $parameter->addAttribute(SensitiveParameter::class);
            }

            if ($multipart && $field->headers !== []) {
                $headers = $this->context->names->resolve($property . ' headers', NameKind::Property, $shape->declarations[$name]->node);

                if (isset($used[$headers])) {
                    throw new GenerationException("Multipart header property [{$headers}] collides on [{$form->className}]. Configure distinct property names.");
                }

                $used[$headers] = true;
                $headerProperties[$name] = $headers;
                $constructor->addPromotedParameter($headers, [])->setPublic()->setType('array');
                $description = [];

                foreach ($field->headers as $header) {
                    $description[] = $header->name . ($header->required ? ' (required)' : '') . ($header->description === null ? '' : ': ' . $header->description);
                }

                $constructor->addComment('@param array<string, string|list<string>> $' . $headers . ' ' . Description::normalize(implode('; ', $description)));
            }
        }

        $bag = null;

        if ($shape->additionalFields !== null) {
            $bag = $this->context->names->resolve('additional fields', NameKind::Property, $form->primary->node);

            if (isset($used[$bag])) {
                throw new GenerationException("Additional-field property [{$bag}] collides on [{$form->className}]. Configure distinct property names.");
            }

            $type = PhpType::mapOf($this->fieldType($shape->additionalFields, $multipart));
            $constructor->addPromotedParameter($bag, [])->setPublic()->setType('array');
            $constructor->addComment('@param ' . $type->document($namespace) . ' $' . $bag);
        }

        MethodParameters::sort($constructor);
        $values = new ValueRenderer($this->context, $namespace, $class);
        $rack = new RackFormRenderer($this->context, $namespace, $class);
        $method = $class->addMethod($multipart ? 'toParts' : 'toQuery')->setReturnType($multipart ? 'array' : 'string');
        $method->addComment($multipart ? 'Create multipart parts without changing caller-owned bytes.' : 'Encode form fields without losing repeated names.');
        $method->addParameter('pointer', '')->setType('string');

        if ($multipart) {
            $method->addComment('@return list<' . Imports::add($namespace, MultipartValue::class) . '>');
        }

        $output = $multipart ? '$parts' : '$pairs';
        $body = $output . " = [];\n";

        foreach ($form->properties as $name => $property) {
            $field = $shape->fields[$name];
            $code = $this->field(
                $field,
                '$this->' . $property,
                (string) $name,
                ValueRenderer::pointer('$pointer', $name),
                isset($headerProperties[$name]) ? '$this->' . $headerProperties[$name] : '[]',
                $multipart,
                $namespace,
                $values,
                $rack,
                true
            );

            if (! in_array((string) $name, $shape->required, true)) {
                $optional = Imports::add($namespace, Optional::class);
                $code = 'if (! $this->' . $property . ' instanceof ' . $optional . ") {\n" . $this->indent($code) . "\n}";
            }

            $body .= "\n" . $code . "\n";
        }

        if ($bag !== null) {
            $exception = Imports::add($namespace, InvalidArgumentException::class);

            foreach (array_diff($shape->required, array_map(strval(...), array_keys($shape->fields))) as $name) {
                $key = ValueRenderer::literal($name);
                $pointer = ValueRenderer::pointer('$pointer', $name);
                $body .= "\nif (! array_key_exists({$key}, \$this->{$bag})) {\n    throw new {$exception}('Missing required form field at [' . {$pointer} . '].');\n}\n";
            }

            $excluded = ValueRenderer::literal(array_fill_keys([...array_keys($shape->fields), ...$shape->excluded], true), 4);
            $code = $this->field($shape->additionalFields, '$value', '(string) $name', '$fieldPointer', '[]', $multipart, $namespace, $values, $rack, false);
            $body .= "\nforeach (\$this->{$bag} as \$name => \$value) {\n"
                . "    \$fieldPointer = \$pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) \$name);\n\n"
                . "    if (isset({$excluded}[\$name])) {\n        throw new {$exception}('Additional form field collides with a declared or excluded name at [' . \$fieldPointer . '].');\n    }\n\n"
                . $this->indent($code) . "\n}\n";
        }

        $method->setBody($body . "\nreturn " . ($multipart ? '$parts;' : "implode('&', \$pairs);"));

        foreach ($values->helpers() as $helper) {
            $this->helpers[$helper] = true;
        }

        return new GeneratedType(ArtifactKind::Form, $form->className, $form->path, $namespace, $class, $form->primary->node, schemaId: $form->primary->address->key());
    }

    /**
     * Describe converted values or raw field carriers, including repeated file parts.
     */
    private function fieldType(FormField $field, bool $multipart): PhpType
    {
        if ($field->codec !== ValueCodec::Raw) {
            return $this->context->types->resolve($field->schema);
        }

        // Raw fields carry bytes. A nullable schema does not define a byte representation for PHP null.
        $type = $multipart ? new PhpType('string|' . StreamInterface::class . '|' . MultipartValue::class) : new PhpType('string');

        if (! in_array('array', $field->types ?? [], true)) {
            return $type;
        }

        $list = PhpType::listOf($type);

        return array_diff($field->types, ['array', 'null']) === [] ? $list : PhpType::union($type, $list);
    }

    /**
     * Convert a field once before expanding its encoded values or multipart parts.
     */
    private function field(FormField $field, string $value, string $name, string $pointer, string $headers, bool $multipart, PhpNamespace $namespace, ValueRenderer $values, RackFormRenderer $rack, bool $property): string
    {
        $nameExpression = $property ? ValueRenderer::literal($name) : $name;
        $converted = $field->codec === ValueCodec::Raw ? $value : ($property && $field->schema !== null
            ? $values->serializeProperty($field->schema, $value, $pointer) : $values->serialize($field->schema, $value, $pointer));
        $body = '$fieldValue = ' . $converted . ";\n";

        if ($field->codec === ValueCodec::Rack) {
            $this->parameters($namespace, 'rackPairs');
            $expression = $rack->pairs($field->schema, $nameExpression, '$fieldValue', $pointer);
            $statement = $multipart
                ? $this->append($field, '$pair[1]', '$pair[0]', $pointer, $headers, true, $namespace)
                : '$pairs[] = urlencode($pair[0]) . \'=\' . urlencode($pair[1]);';

            return $body . "\nforeach ({$expression} as \$pair) {\n" . $this->indent($statement) . "\n}";
        }

        if ($field->codec === ValueCodec::Style) {
            $parameters = $this->parameters($namespace, 'pairs');
            $separator = ValueRenderer::literal(match ($field->collectionFormat ?? $field->style) {
                'ssv', 'spaceDelimited' => ' ', 'tsv' => "\t", 'pipes', 'pipeDelimited' => '|', default => ',',
            });
            $explode = ValueRenderer::literal($field->explode);
            $deep = ValueRenderer::literal($field->style === 'deepObject');
            $reserved = ValueRenderer::literal($field->allowReserved);
            $encoding = $multipart ? 'none' : 'form';
            $statement = $multipart
                ? $this->append($field, '$pair[1]', '$pair[0]', $pointer, $headers, true, $namespace)
                : '$pairs[] = $pair[0] . \'=\' . $pair[1];';

            return $body . "\nforeach ({$parameters}::pairs({$nameExpression}, \$fieldValue, {$explode}, {$pointer}, {$separator}, {$deep}, '{$encoding}', {$reserved}) as \$pair) {\n"
                . $this->indent($statement) . "\n}";
        }

        $types = $field->codec === ValueCodec::Raw
            ? ($field->types === null ? null : array_values(array_diff($field->types, ['null'])))
            : ($field->schema === null ? null : $this->context->schema($field->schema)->types);
        $repeated = $field->codec === ValueCodec::Raw ? in_array('array', $types ?? [], true) : ($types === null || in_array('array', $types, true));

        if ($repeated) {
            $repeatedName = $this->context->model->definition->bracketedArrays
                ? ($property ? ValueRenderer::literal($name . '[]') : $name . " . '[]'")
                : $nameExpression;
            $itemPointer = $multipart ? '$partPointer' : '$itemPointer';
            $statement = $this->encoded($field, '$item', $itemPointer, $namespace, ! $multipart);
            $append = $this->append($field, $statement, $repeatedName, $itemPointer, $headers, $multipart, $namespace);
            $list = $field->codec === ValueCodec::Raw
                ? $this->parameters($namespace, 'list') . "::list(\$fieldValue, {$pointer})" : '$fieldValue';
            $loop = "foreach ({$list} as \$index => \$item) {\n    {$itemPointer} = {$pointer} . '/' . \$index;\n"
                . $this->indent($append) . "\n}";

            if ($types !== null && array_diff($types, ['array']) === []) {
                return $body . "\n" . $loop;
            }

            $single = $this->append($field, $this->encoded($field, '$fieldValue', $pointer, $namespace, ! $multipart && ! $property), $nameExpression, $pointer, $headers, $multipart, $namespace);

            return $body . "\nif (is_array(\$fieldValue)) {\n" . $this->indent($loop) . "\n} else {\n" . $this->indent($single) . "\n}";
        }

        return $body . $this->append($field, $this->encoded($field, '$fieldValue', $pointer, $namespace, ! $multipart && ! $property), $nameExpression, $pointer, $headers, $multipart, $namespace);
    }

    /**
     * Encode one content value after any repeated-field expansion.
     */
    private function encoded(FormField $field, string $value, string $pointer, PhpNamespace $namespace, bool $checkRawString = false): string
    {
        return match ($field->codec) {
            ValueCodec::Json => Imports::add($namespace, Json::class) . "::encode({$value})",
            ValueCodec::Text => $this->parameters($namespace, 'scalar') . "::scalar({$value}, {$pointer})",
            ValueCodec::Raw => $checkRawString ? $this->parameters($namespace, 'string') . "::string({$value}, {$pointer})" : $value,
            default => $value,
        };
    }

    /**
     * Append an encoded value without collapsing repeated names or buffering streams.
     */
    private function append(FormField $field, string $value, string $name, string $pointer, string $headers, bool $multipart, PhpNamespace $namespace): string
    {
        if (! $multipart) {
            return "\$pairs[] = urlencode({$name}) . '=' . urlencode({$value});";
        }

        $type = count($field->contentTypes) === 1 ? $field->contentTypes[0] : null;
        $defaults = $type !== null && ! $type->isRange() && ($type->type !== 'text' || $type->subtype !== 'plain' || $type->parameters !== [])
            ? ['Content-Type' => $type->value] : [];
        $required = array_values(array_map(static fn ($header): string => $header->name, array_filter($field->headers, static fn ($header): bool => $header->required)));
        $arguments = [$name, $value, $pointer, ValueRenderer::literal($defaults), $headers, ValueRenderer::literal($required)];

        while (count($arguments) > 3 && end($arguments) === '[]') {
            array_pop($arguments);
        }

        return '$parts[] = ' . $this->parameters($namespace, 'part') . '::part(' . implode(', ', $arguments) . ');';
    }

    /**
     * Import the shared parameter helper and record the method this form uses.
     */
    private function parameters(PhpNamespace $namespace, string $method): string
    {
        $this->parameterHelpers[$method] = true;

        return Imports::add($namespace, $this->context->model->definition->package->namespace . '\Support\Parameters');
    }

    /**
     * Indent a generated statement inside a branch or loop.
     */
    private function indent(string $code): string
    {
        return '    ' . str_replace("\n", "\n    ", $code);
    }
}
