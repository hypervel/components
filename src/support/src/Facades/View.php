<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static void addExtension(string $extension, string $engine, \Closure|null $resolver = null)
 * @method static void addLocation(string $location)
 * @method static void addLoop(mixed $data)
 * @method static \Hypervel\View\Factory addNamespace(string $namespace, array<int, string>|string $hints)
 * @method static string appendSection()
 * @method static void callComposer(\Hypervel\Contracts\View\View $view)
 * @method static void callCreator(\Hypervel\Contracts\View\View $view)
 * @method static array<int, null|\Closure> composer(array<int, string>|string $views, \Closure|string $callback)
 * @method static array<int, null|\Closure> composers(array<string, array<int, string>|string> $composers)
 * @method static array<int, null|\Closure> creator(array<int, string>|string $views, \Closure|string $callback)
 * @method static void decrementRender()
 * @method static bool doneRendering()
 * @method static void endSlot()
 * @method static bool exists(string $view)
 * @method static \Hypervel\Contracts\View\View file(string $path, array<string, mixed>|\Hypervel\Contracts\Support\Arrayable<array<array-key, mixed>> $data = [], array<string, mixed> $mergeData = [])
 * @method static \Hypervel\Contracts\View\View first(array<int, string> $views, array<string, mixed>|\Hypervel\Contracts\Support\Arrayable<array<array-key, mixed>> $data = [], array<string, mixed> $mergeData = [])
 * @method static void flushFragments()
 * @method static void flushMacros()
 * @method static void flushSections()
 * @method static void flushStacks()
 * @method static void flushState()
 * @method static void flushStateIfDoneRendering()
 * @method static mixed getConsumableComponentData(string $key, mixed $default = null)
 * @method static \Hypervel\Contracts\Container\Container getContainer()
 * @method static \Hypervel\Contracts\Events\Dispatcher getDispatcher()
 * @method static \Hypervel\Contracts\View\Engine getEngineFromPath(string $path)
 * @method static \Hypervel\View\Engines\EngineResolver getEngineResolver()
 * @method static array<string, string> getExtensions()
 * @method static \Hypervel\View\ViewFinderInterface getFinder()
 * @method static mixed getFragment(string $name, string|null $default = null)
 * @method static array<string, string> getFragments()
 * @method static \stdClass|null getLastLoop()
 * @method static array<int, array{iteration: int, index: int, remaining: ?int, count: ?int, first: bool, last: ?bool, odd: bool, even: bool, depth: int, parent: ?\stdClass}> getLoopStack()
 * @method static mixed getSection(string $name, string|null $default = null)
 * @method static array<string, string> getSections()
 * @method static array<string, mixed> getShared()
 * @method static bool hasMacro(string $name)
 * @method static bool hasRenderedObservers()
 * @method static bool hasRenderedOnce(string $id)
 * @method static bool hasSection(string $name)
 * @method static void incrementLoopIndices()
 * @method static void incrementRender()
 * @method static void inject(string $section, string $content)
 * @method static bool isStackEmpty(string $section)
 * @method static void macro(string $name, callable $macro)
 * @method static \Hypervel\Contracts\View\View make(string $view, array<string, mixed>|\Hypervel\Contracts\Support\Arrayable<array<array-key, mixed>> $data = [], array<string, mixed> $mergeData = [])
 * @method static void markAsRenderedOnce(string $id)
 * @method static array<string, mixed> mergeSharedData(array<string, mixed> $data)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static void notifyRendered(\Hypervel\Contracts\View\View $view, \Throwable|null $exception)
 * @method static void notifyRendering(\Hypervel\Contracts\View\View $view)
 * @method static void observeRendered(callable $observer)
 * @method static void observeRendering(callable $observer)
 * @method static string parentPlaceholder(string $section = '')
 * @method static void popLoop()
 * @method static void prependLocation(string $location)
 * @method static \Hypervel\View\Factory prependNamespace(string $namespace, array<int, string>|string $hints)
 * @method static string renderComponent()
 * @method static string renderEach(string $view, array<array-key, mixed> $data, string $iterator, string $empty = 'raw|')
 * @method static string renderTranslation()
 * @method static string renderUnless(bool $condition, string $view, array<string, mixed>|\Hypervel\Contracts\Support\Arrayable<array<array-key, mixed>> $data = [], array<string, mixed> $mergeData = [])
 * @method static string renderWhen(bool $condition, string $view, array<string, mixed>|\Hypervel\Contracts\Support\Arrayable<array<array-key, mixed>> $data = [], array<string, mixed> $mergeData = [])
 * @method static \Hypervel\View\Factory replaceNamespace(string $namespace, array<int, string>|string $hints)
 * @method static bool sectionMissing(string $name)
 * @method static void setContainer(\Hypervel\Contracts\Container\Container $container)
 * @method static void setDispatcher(\Hypervel\Contracts\Events\Dispatcher $events)
 * @method static void setFinder(\Hypervel\View\ViewFinderInterface $finder)
 * @method static mixed share(array<string, mixed>|string $key, mixed $value = null)
 * @method static mixed shared(string $key, mixed $default = null)
 * @method static void slot(string $name, string|null $content = null, array<string, mixed> $attributes = [])
 * @method static void startComponent(\Hypervel\Contracts\View\View|\Hypervel\Contracts\Support\Htmlable|\Hypervel\View\RawTemplate|\Closure|string $view, array<string, mixed> $data = [])
 * @method static void startComponentFirst(array<int, string> $names, array<string, mixed> $data = [])
 * @method static void startFragment(string $fragment)
 * @method static void startPrepend(string $section, string $content = '')
 * @method static void startPush(string $section, string $content = '')
 * @method static void startSection(string $section, \Hypervel\Contracts\View\View|string|null $content = null)
 * @method static void startTranslation(array<array-key, mixed> $replacements = [])
 * @method static string stopFragment()
 * @method static string stopPrepend()
 * @method static string stopPush()
 * @method static string stopSection(bool $overwrite = false)
 * @method static string yieldContent(string $section, \Hypervel\Contracts\View\View|string $default = '')
 * @method static string yieldPushContent(string $section, string $default = '')
 * @method static string yieldSection()
 *
 * @see \Hypervel\View\Factory
 */
class View extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'view';
    }
}
