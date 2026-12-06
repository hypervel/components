<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use GuzzleHttp\Psr7\Utils;
use Hypervel\Data\Optional;
use Hypervel\Saloon\Contracts\Body\BodyRepository;
use Hypervel\Saloon\Repositories\Body\MultipartBodyRepository;
use Hypervel\Saloon\Traits\Body\HasStreamBody;
use Hypervel\Saloon\Traits\Body\HasStringBody;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\PhpType;
use Hypervel\SdkGenerator\OpenApi\Model\BodyEncoder;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledRequestBody;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\Support\Json;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\Literal;
use Nette\PhpGenerator\Method;
use Nette\PhpGenerator\PhpNamespace;
use Psr\Http\Message\StreamInterface;
use SensitiveParameter;

use function array_any;

class BodyRenderer
{
    private readonly string $property;

    /**
     * Keep one request's body binding separate from its transport repository.
     */
    public function __construct(
        private readonly GenerationContext $context,
        private readonly PhpNamespace $namespace,
        private readonly ValueRenderer $values,
        private readonly CompiledRequestBody $body,
    ) {
        $this->property = $context->names->resolve($body->source->name, NameKind::Parameter, $body->source->rawSource->node);
    }

    /**
     * Add the same body input to a request constructor or resource method.
     */
    public function addParameter(Method $constructor, bool $promoted = true): void
    {
        if (isset($constructor->getParameters()[$this->property])) {
            throw new GenerationException("Request body [{$this->property}] at [{$this->body->source->rawSource->node->location}] collides with a parameter. Configure a naming callback.");
        }

        $type = match ($this->body->encoder) {
            BodyEncoder::Form, BodyEncoder::Multipart => new PhpType($this->context->classes->form($this->body)->className),
            BodyEncoder::Xml => new PhpType('string'),
            BodyEncoder::Stream => new PhpType('string|' . StreamInterface::class),
            BodyEncoder::Text => $this->body->schema === null ? new PhpType('string') : $this->context->types->resolve($this->body->schema),
            BodyEncoder::Json => $this->context->types->resolve($this->body->schema),
        };

        if (! $this->body->source->required) {
            $type = PhpType::union($type, new PhpType(Optional::class));
        }

        $parameter = $promoted ? $constructor->addPromotedParameter($this->property)->setProtected() : $constructor->addParameter($this->property);
        $parameter->setType($type->signature($this->namespace));

        if (! $this->body->source->required) {
            $parameter->setDefaultValue(new Literal('new ' . Imports::add($this->namespace, Optional::class)));
        }

        $description = Description::normalize($this->body->source->description);

        if ($description !== null || $type->doc !== (new PhpType($type->native))->doc) {
            $constructor->addComment('@param ' . $type->document($this->namespace) . ' $' . $this->property . ($description === null ? '' : ' ' . $description));
        }

        if ($this->body->schema !== null && array_any(
            $this->context->schema($this->body->schema)->composition->branches,
            static fn (Schema $schema): bool => $schema->format === 'password',
        )) {
            $this->namespace->addUse(SensitiveParameter::class);
            $parameter->addAttribute(SensitiveParameter::class);
        }
    }

    /**
     * Add the body input and its framework-owned encoding entry point.
     *
     * @return list<string>
     */
    public function render(ClassType $class, Method $constructor): array
    {
        $this->addParameter($constructor);

        $value = '$this->' . $this->property;
        $prefix = $this->body->source->required ? ''
            : 'if (' . $value . ' instanceof ' . Imports::add($this->namespace, Optional::class) . ") {\n    return null;\n}\n\n";

        if ($this->body->encoder === BodyEncoder::Multipart) {
            $this->namespace->addUse(BodyRepository::class);
            $repository = Imports::add($this->namespace, MultipartBodyRepository::class);
            $class->addMethod('defaultBodyRepository')->setProtected()->setReturnType('?' . BodyRepository::class)
                ->addComment('Create a multipart repository only when the form is present.')
                ->setBody($prefix . "return new {$repository}({$value}->toParts('/body'));");

            return ['defaultBodyRepository'];
        }

        $stream = $this->body->encoder === BodyEncoder::Stream;
        $trait = $stream ? HasStreamBody::class : HasStringBody::class;
        $this->namespace->addUse($trait);
        $class->addTrait($trait);
        $method = $class->addMethod('defaultBody')->setProtected()->setReturnType($stream ? '?' . StreamInterface::class : '?string')
            ->addComment('Encode the supplied body without applying presentation transforms.');
        $encoded = match ($this->body->encoder) {
            BodyEncoder::Json => Imports::add($this->namespace, Json::class) . '::encode(' . $this->values->serializeProperty($this->body->schema, $value, "'/body'") . ')',
            BodyEncoder::Text => $this->body->schema === null ? $value : $this->values->serializeProperty($this->body->schema, $value, "'/body'"),
            BodyEncoder::Xml => $value,
            BodyEncoder::Form => $value . "->toQuery('/body')",
            BodyEncoder::Stream => 'is_string(' . $value . ') ? ' . Imports::add($this->namespace, Utils::class) . "::streamFor({$value}) : {$value}",
        };
        $method->setBody($prefix . 'return ' . $encoded . ';');

        return ['defaultBody'];
    }

    /**
     * Supply the selected media only for present non-multipart bodies.
     */
    public function headers(): string
    {
        if ($this->body->encoder === BodyEncoder::Multipart) {
            return '';
        }

        $statement = "\$headers['Content-Type'] = " . ValueRenderer::literal($this->body->media->type->value) . ';';

        return $this->body->source->required ? $statement
            : 'if (! $this->' . $this->property . ' instanceof ' . Imports::add($this->namespace, Optional::class) . ") {\n    {$statement}\n}";
    }
}
