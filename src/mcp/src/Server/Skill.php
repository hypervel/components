<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server;

use DateTimeInterface;
use Hypervel\Container\Container;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Mcp\Server\Attributes\Uri;
use Hypervel\Mcp\Server\Concerns\ReadsAttributes;
use Hypervel\Mcp\Server\Skills\InlineSkill;
use Hypervel\Mcp\Server\Skills\SkillResource;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Frontmatter;
use InvalidArgumentException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Stringable;
use Throwable;

use function array_map;
use function basename;
use function count;
use function explode;
use function filesize;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_finite;
use function is_float;
use function ltrim;
use function method_exists;
use function rawurldecode;
use function realpath;
use function rtrim;
use function sort;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * @implements Arrayable<array<string, mixed>>
 */
abstract class Skill implements Arrayable
{
    use ReadsAttributes;

    public const int MAX_FILES = 512;

    public const int MAX_SIZE = 16_777_216;

    /** @var null|list<string> Validated paths on the server's per-request clone. */
    private ?array $registeredFiles = null;

    /**
     * Create a skill from its contents instead of a folder.
     *
     * @param array<array-key, string|Stringable> $files
     */
    public static function make(string $name, Stringable|string $description, Stringable|string $instructions, array $files = []): InlineSkill
    {
        return new InlineSkill($name, $description, $instructions, $files);
    }

    /**
     * Get the skill directory path.
     */
    abstract public function path(): string;

    /**
     * Resolve the absolute skill directory path.
     */
    public function directory(): string
    {
        $path = rtrim($this->path(), '/');

        if (str_starts_with($path, '/')) {
            return $path;
        }

        if (($module = Container::getInstance()->make(ModuleRegistry::class)->forClass(static::class)) !== null) {
            return $module->path($path === '' ? 'resources' : 'resources/' . ltrim($path, '/'));
        }

        return resource_path($path);
    }

    /**
     * Get the canonical SKILL.md URI for this skill.
     */
    public function uri(): string
    {
        return $this->uriFor($this->frontmatter());
    }

    /**
     * Determine whether the skill may be registered for this request.
     */
    public function eligibleForRegistration(): bool
    {
        if (method_exists($this, 'shouldRegister')) {
            return (bool) Container::getInstance()->call([$this, 'shouldRegister']);
        }

        return true;
    }

    /**
     * Parse and return the validated SKILL.md frontmatter.
     *
     * @return array<string, mixed>&array{name: string, description: string}
     */
    public function frontmatter(): array
    {
        return once(fn (): array => $this->parse($this->read('SKILL.md')));
    }

    /**
     * List the relative paths of all publishable files in the skill directory.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $directory = $this->directory();

        if (! is_dir($directory)) {
            throw new InvalidArgumentException("The skill directory [{$directory}] does not exist.");
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            fn (SplFileInfo $file): bool => ! str_starts_with($file->getFilename(), '.') && ! $file->isLink(),
        ));

        $files = [];
        $size = 0;

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            $files[] = substr($file->getPathname(), strlen($directory) + 1);
            $size += $file->getSize();

            if (count($files) > self::MAX_FILES || $size > self::MAX_SIZE) {
                throw new InvalidArgumentException(sprintf(
                    'The skill [%s] must not contain more than %d files or %d MiB.',
                    $directory,
                    self::MAX_FILES,
                    self::MAX_SIZE / 1_048_576,
                ));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Keep the validated file list for this request.
     *
     * @internal
     */
    public function registerFiles(): void
    {
        $this->registeredFiles = $this->files();
    }

    /**
     * Read a file inside the skill directory.
     */
    public function read(string $file): string
    {
        $directory = realpath($this->directory());
        $path = realpath($this->directory() . DIRECTORY_SEPARATOR . $file);

        if ($directory === false
            || $path === false
            || ! str_starts_with($path, $directory . DIRECTORY_SEPARATOR)
            || ! is_file($path)
            || filesize($path) > self::MAX_SIZE) {
            throw new InvalidArgumentException("The skill file [{$file}] is not readable.");
        }

        return (string) file_get_contents($path);
    }

    /**
     * Create a resource wrapper for a file in the skill directory.
     */
    public function resource(string $file): SkillResource
    {
        return $this->makeResource($this->frontmatter(), $file);
    }

    /**
     * Resolve a skill resource matching the given URI.
     */
    public function resourceFor(string $uri): ?SkillResource
    {
        $frontmatter = $this->frontmatter();
        $base = rawurldecode($this->fileUri($this->uriFor($frontmatter), ''));
        $uri = rawurldecode($uri);

        if (! str_starts_with($uri, $base)) {
            return null;
        }

        $file = substr($uri, strlen($base));

        return in_array($file, $this->registeredFiles ?? $this->files(), true) ? $this->makeResource($frontmatter, $file) : null;
    }

    /**
     * Convert the skill and its resource manifest to an array.
     *
     * @return array{uri: string, frontmatter: array<string, mixed>, resources: list<array{uri: string, digest: string, size: int}>}
     */
    public function toArray(): array
    {
        $contents = $this->read('SKILL.md');
        $frontmatter = $this->frontmatter();
        $uri = $this->uriFor($frontmatter);

        return [
            'uri' => $uri,
            'frontmatter' => $frontmatter,
            'resources' => array_map(function (string $file) use ($contents, $uri): array {
                $bytes = $file === 'SKILL.md' ? $contents : $this->read($file);

                return [
                    'uri' => $this->fileUri($uri, $file),
                    'digest' => 'sha256:' . hash('sha256', $bytes),
                    'size' => strlen($bytes),
                ];
            }, $this->registeredFiles ?? $this->files()),
        ];
    }

    /**
     * Parse and validate the YAML frontmatter of a SKILL.md document.
     *
     * @return array<string, mixed>&array{name: string, description: string}
     */
    protected function parse(string $contents): array
    {
        // Use hypervel/yaml (YAML 1.2 core schema) instead of symfony/yaml as in upstream Laravel.
        $parts = Frontmatter::split($contents);

        if (! $parts->hasFrontmatter()) {
            throw $this->invalidFrontmatter('The SKILL.md file must start with a YAML frontmatter block.');
        }

        try {
            $frontmatter = $parts->metadata();
        } catch (ParseException $parseException) {
            $reason = $parseException->diagnostic->code === 'NON_MAPPING_ROOT'
                ? 'The frontmatter must be a YAML mapping.'
                : $parseException->getMessage();

            throw $this->invalidFrontmatter($reason, $parseException);
        } catch (ConversionException|DepthLimitException $exception) {
            throw $this->invalidFrontmatter($exception->getMessage(), $exception);
        }

        $frontmatter = $this->normalize($frontmatter);

        $validator = Validator::make($frontmatter, [
            'name' => ['required', 'string', 'max:64', 'regex:/\A[\p{Ll}\p{Lo}\p{N}]+(?:-[\p{Ll}\p{Lo}\p{N}]+)*\z/u'],
            'description' => ['required', 'string', 'max:1024'],
            'compatibility' => ['sometimes', 'string', 'max:500'],
            'metadata' => ['sometimes', 'array'],
            'metadata.*' => ['string'],
        ]);

        if ($validator->fails()) {
            throw $this->invalidFrontmatter(implode(' ', $validator->errors()->all()));
        }

        if ($frontmatter['name'] !== basename($this->directory())) {
            throw new InvalidArgumentException("The skill name [{$frontmatter['name']}] must match its directory [{$this->directory()}].");
        }

        /** @var array<string, mixed>&array{name: string, description: string} $frontmatter */
        return $frontmatter;
    }

    /**
     * Normalize parsed YAML values for JSON serialization.
     */
    protected function normalize(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('H:i:s') === '00:00:00' && $value->getOffset() === 0
                ? $value->format('Y-m-d')
                : $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof BigInteger) {
            return $value->toString();
        }

        if (is_float($value) && ! is_finite($value)) {
            throw $this->invalidFrontmatter('The frontmatter must not contain non-finite numbers.');
        }

        return is_array($value) ? array_map($this->normalize(...), $value) : $value;
    }

    /**
     * Resolve and validate the skill URI from its frontmatter and attribute.
     *
     * @param array{name: string} $frontmatter
     */
    protected function uriFor(array $frontmatter): string
    {
        $uri = $this->resolveAttribute(Uri::class)->value ?? 'skill://' . \rawurlencode($frontmatter['name']) . '/SKILL.md';

        if (! str_ends_with($uri, '/SKILL.md') || rawurldecode(basename(substr($uri, 0, -strlen('/SKILL.md')))) !== $frontmatter['name']) {
            throw new InvalidArgumentException("The skill URI [{$uri}] must end with [/{$frontmatter['name']}/SKILL.md].");
        }

        return $uri;
    }

    /**
     * Build the encoded URI for a file within the skill.
     */
    protected function fileUri(string $uri, string $file): string
    {
        return substr($uri, 0, -strlen('SKILL.md')) . implode('/', array_map(rawurlencode(...), explode('/', $file)));
    }

    /**
     * Build a SkillResource for the given skill file.
     *
     * @param array{name: string, description: string} $frontmatter
     */
    protected function makeResource(array $frontmatter, string $file): SkillResource
    {
        $name = $frontmatter['name'];
        $uri = $this->fileUri($this->uriFor($frontmatter), $file);

        return $file === 'SKILL.md'
            ? new SkillResource($this, $file, $uri, $name, $name, $frontmatter['description'])
            : new SkillResource($this, $file, $uri, $file, $file, "The [{$file}] file of the [{$name}] skill.");
    }

    /**
     * Create an exception describing invalid SKILL.md frontmatter.
     */
    protected function invalidFrontmatter(string $reason, ?Throwable $previous = null): InvalidArgumentException
    {
        return new InvalidArgumentException(
            "The skill [{$this->directory()}] has an invalid SKILL.md frontmatter: {$reason}",
            previous: $previous,
        );
    }
}
