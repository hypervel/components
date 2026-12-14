<?php

declare(strict_types=1);

namespace Hypervel\Tests\Translation;

use Hypervel\Contracts\Translation\Loader;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use Hypervel\Tests\Translation\Fixtures\Enums\Bar;
use Hypervel\Tests\Translation\Fixtures\Enums\Baz;
use Hypervel\Tests\Translation\Fixtures\Enums\Foo;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\FileLoader;
use Hypervel\Translation\MessageSelector;
use Hypervel\Translation\MissingTranslationGroups;
use Hypervel\Translation\Translator;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use TypeError;

use function array_map;
use function array_merge;
use function array_sum;

class TranslationTranslatorTest extends TestCase
{
    use VerifiesDoubles;

    public function testSetLocaleRejectsPathTraversal(): void
    {
        $t = new Translator($this->getLoader(), 'en');

        foreach (['../secret', '..\secret', '..', "en\0"] as $locale) {
            try {
                $t->setLocale($locale);

                $this->fail("Locale [{$locale}] should have been rejected.");
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Invalid characters present in locale.', $e->getMessage());
            }
        }

        $this->assertSame('en', $t->getLocale());
    }

    public function testHasMethodReturnsFalseWhenReturnedTranslationIsNull(): void
    {
        $translator = $this->getMockBuilder(Translator::class)->onlyMethods(['get'])->setConstructorArgs([$this->getLoader(), 'en'])->getMock();
        $translator->expects($this->once())->method('get')->with('foo', [], 'bar')->willReturn('foo');
        $this->assertFalse($translator->has('foo', 'bar'));

        $translator = $this->getMockBuilder(Translator::class)->onlyMethods(['get'])->setConstructorArgs([$this->getLoader(), 'en'])->getMock();
        $translator->expects($this->once())->method('get')->with('foo', [], 'bar')->willReturn('bar');
        $this->assertTrue($translator->has('foo', 'bar'));

        $translator = $this->getMockBuilder(Translator::class)->onlyMethods(['get'])->setConstructorArgs([$this->getLoader(), 'en'])->getMock();
        $translator->expects($this->once())->method('get')->with('foo', [], 'bar', false)->willReturn('bar');
        $this->assertTrue($translator->hasForLocale('foo', 'bar'));

        $translator = $this->getMockBuilder(Translator::class)->onlyMethods(['get'])->setConstructorArgs([$this->getLoader(), 'en'])->getMock();
        $translator->expects($this->once())->method('get')->with('foo', [], 'bar', false)->willReturn('foo');
        $this->assertFalse($translator->hasForLocale('foo', 'bar'));

        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'foo', '*')->returns(['foo' => 'bar']);
        $this->assertTrue($translator->hasForLocale('foo'));

        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'foo', '*')->returns([]);
        $this->assertFalse($translator->hasForLocale('foo'));
    }

    public function testHasSuppressesMissingKeyCallbacks(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $calls = 0;
        $translator->handleMissingKeysUsing(function () use (&$calls): string {
            ++$calls;

            return 'handled';
        });

        $this->assertFalse($translator->has('messages.missing'));
        $this->assertSame(0, $calls);
    }

    public function testGetMethodProperlyLoadsAndRetrievesItem(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['foo' => 'foo', 'baz' => 'breeze :foo', 'qux' => ['tree :foo', 'breeze :foo']]);
        $this->assertEquals(['tree bar', 'breeze bar'], $translator->get('foo::bar.qux', ['foo' => 'bar'], 'en'));
        $this->assertSame('breeze bar', $translator->get('foo::bar.baz', ['foo' => 'bar'], 'en'));
        $this->assertSame('foo', $translator->get('foo::bar.foo'));
    }

    public function testGetMethodProperlyLoadsAndRetrievesArrayItem(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['foo' => 'foo', 'baz' => 'breeze :foo', 'qux' => ['tree :foo', 'breeze :foo', 'beep' => ['rock' => 'tree :foo']]]);
        $this->assertEquals(['foo' => 'foo', 'baz' => 'breeze bar', 'qux' => ['tree bar', 'breeze bar', 'beep' => ['rock' => 'tree bar']]], $translator->get('foo::bar', ['foo' => 'bar'], 'en'));
        $this->assertSame('breeze bar', $translator->get('foo::bar.baz', ['foo' => 'bar'], 'en'));
        $this->assertSame('foo', $translator->get('foo::bar.foo'));
    }

    public function testStringMethodProperlyLoadsAndRetrievesStringItem(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['baz' => 'breeze :foo']);

        $this->assertSame('breeze bar', $translator->string('foo::bar.baz', ['foo' => 'bar'], 'en'));
    }

    public function testStringMethodThrowsExceptionForArrayItem(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['baz' => ['breeze']]);
        $this->expectExceptionObject(new InvalidArgumentException('Translation value for key [foo::bar.baz] must be a string, array given.'));

        $translator->string('foo::bar.baz', [], 'en');
    }

    public function testArrayMethodProperlyLoadsAndRetrievesArrayItem(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['baz' => ['breeze :foo']]);

        $this->assertSame(['breeze bar'], $translator->array('foo::bar.baz', ['foo' => 'bar'], 'en'));
    }

    public function testEmptyArrayItemDoesNotFallBackWhileEmptyGroupRemainsMissing(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->setFallback('lv');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['empty' => []]);
        $translator->getLoader()->allows('load')->with('lv', 'bar', 'foo')->returns(['empty' => ['fallback']]);
        $translator->getLoader()->expects('load')->with('en', 'missing', 'foo')->returns([]);
        $translator->getLoader()->expects('load')->with('lv', 'missing', 'foo')->returns([]);

        $this->assertSame([], $translator->get('foo::bar.empty'));
        $this->assertTrue($translator->has('foo::bar.empty'));
        $this->assertSame([], $translator->array('foo::bar.empty'));
        $this->assertSame('foo::missing', $translator->get('foo::missing'));
    }

    public function testLiteralDottedKeysTakePrecedenceOverNestedTranslationsEvenWhenNull(): void
    {
        $loader = (new ArrayLoader)->addMessages('en', 'labels', [
            'user.name' => 'Name',
            'user.email' => null,
            'user' => ['name' => 'Nested name', 'email' => 'Nested email', 'id' => 'ID'],
        ], 'admin');
        $translator = new Translator($loader, 'en');

        $this->assertSame('Name', $translator->get('admin::labels.user.name'));
        $this->assertSame('admin::labels.user.email', $translator->get('admin::labels.user.email'));
        $this->assertSame('ID', $translator->get('admin::labels.user.id'));
    }

    public function testArrayMethodThrowsExceptionForStringItem(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['baz' => 'breeze']);
        $this->expectExceptionObject(new InvalidArgumentException('Translation value for key [foo::bar.baz] must be an array, string given.'));

        $translator->array('foo::bar.baz', [], 'en');
    }

    public function testGetMethodForNonExistingReturnsSameKey(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['foo' => 'foo', 'baz' => 'breeze :foo', 'qux' => ['tree :foo', 'breeze :foo']]);
        $translator->getLoader()->expects('load')->with('en', 'unknown', 'foo')->returns([]);
        $this->assertSame('foo::unknown', $translator->get('foo::unknown', ['foo' => 'bar'], 'en'));
        $this->assertSame('foo::bar.unknown', $translator->get('foo::bar.unknown', ['foo' => 'bar'], 'en'));
        $this->assertSame('foo::unknown.bar', $translator->get('foo::unknown.bar'));
    }

    public function testTransMethodProperlyLoadsAndRetrievesItemWithHTMLInTheMessage(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'foo', '*')->returns(['bar' => 'breeze <p>test</p>']);
        $this->assertSame('breeze <p>test</p>', $translator->get('foo.bar', [], 'en'));
    }

    public function testGetMethodProperlyLoadsAndRetrievesItemWithCapitalization(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['foo' => 'foo', 'baz' => 'breeze :0 :Foo :BAR']);
        $this->assertSame('breeze john Bar FOO', $translator->get('foo::bar.baz', ['john', 'foo' => 'bar', 'bar' => 'foo'], 'en'));
        $this->assertSame('foo', $translator->get('foo::bar.foo'));
    }

    public function testGetMethodProperlyLoadsAndRetrievesItemWithLongestReplacementsFirst(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns(['foo' => 'foo', 'baz' => 'breeze :foo :foobar']);
        $this->assertSame('breeze bar taylor', $translator->get('foo::bar.baz', ['foo' => 'bar', 'foobar' => 'taylor'], 'en'));
        $this->assertSame('breeze foo bar baz taylor', $translator->get('foo::bar.baz', ['foo' => 'foo bar baz', 'foobar' => 'taylor'], 'en'));
        $this->assertSame('foo', $translator->get('foo::bar.foo'));
    }

    public function testGetMethodProperlyLoadsAndRetrievesItemForFallback(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->setFallback('lv');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'bar', 'foo')->returns([]);
        $translator->getLoader()->expects('load')->with('lv', 'bar', 'foo')->returns(['foo' => 'foo', 'baz' => 'breeze :foo']);
        $this->assertSame('breeze bar', $translator->get('foo::bar.baz', ['foo' => 'bar'], 'en'));
        $this->assertSame('foo', $translator->get('foo::bar.foo'));
    }

    public function testFallbackLocaleCanBeReadAndChanged(): void
    {
        $translator = new Translator($this->getLoader(), 'en');

        $this->assertSame('', $translator->getFallback());

        $translator->setFallback('lv');

        $this->assertSame('lv', $translator->getFallback());
    }

    public function testBaseLocaleCanBeChangedWithoutReplacingCurrentRequestOverride(): void
    {
        $translator = new Translator($this->getLoader(), 'en');

        $translator->setBaseLocale('fr');

        $this->assertSame('fr', $translator->getLocale());

        $translator->setLocale('de');
        $translator->setBaseLocale('es');

        $this->assertSame('de', $translator->getLocale());
    }

    public function testGetDoesNotCallGetLineTwiceForMissingKeyWhenLocaleMatchesFallback(): void
    {
        $translator = $this->getMockBuilder(Translator::class)->onlyMethods(['getLine'])->setConstructorArgs([$this->getLoader(), 'en'])->getMock();
        $translator->setFallback('en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);

        $translator->expects($this->once())->method('getLine')->with('*', 'messages', 'en', 'test', [])->willReturn(null);

        $translator->get('messages.test', [], 'en');
    }

    public function testGetMethodProperlyLoadsAndRetrievesItemForGlobalNamespace(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'foo', '*')->returns(['bar' => 'breeze :foo']);
        $this->assertSame('breeze bar', $translator->get('foo.bar', ['foo' => 'bar']));
    }

    public function testLinesAddedBeforeLoadingPreserveAndOverrideLoaderLines(): void
    {
        $loader = (new ArrayLoader)->addMessages('en', 'messages', [
            'file' => 'from file',
            'override' => 'from file',
        ]);
        $translator = new Translator($loader, 'en');

        $translator->addLines([
            'messages.added' => 'registered',
            'messages.override' => 'registered',
        ], 'en');

        $this->assertSame('from file', $translator->get('messages.file'));
        $this->assertSame('registered', $translator->get('messages.added'));
        $this->assertSame('registered', $translator->get('messages.override'));
    }

    public function testLinesAddedBeforeLoadingAreAppliedInCallOrder(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');

        $translator->addLines(['messages.parent.child' => 'first'], 'en');
        $translator->addLines(['messages.parent' => 'replacement'], 'en');
        $translator->addLines(['messages.parent.child' => 'last'], 'en');

        $this->assertSame(['child' => 'last'], $translator->array('messages.parent'));
    }

    public function testEmptyGroupsAreLoadedOnceWithinAnExecution(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'messages', '*')->returns([]);

        $this->assertSame('messages.missing', $translator->get('messages.missing'));
        $this->assertSame('messages.other', $translator->get('messages.other'));
    }

    public function testArbitraryMissingGroupsRemainExecutionScoped(): void
    {
        $loader = new CountingTranslationLoader;
        $translator = new TranslationTranslatorStub($loader, 'en');

        for ($index = 0; $index < 1000; ++$index) {
            $translator->get("group{$index}.missing");
        }

        $this->assertSame([], $translator->loadedGroups());
        $this->assertSame(1001, $loader->loadCount);
        $this->assertSame(1001, $this->missingGroupCount($translator->missingGroups()));
    }

    public function testArbitraryMissingLocalesRemainExecutionScoped(): void
    {
        $loader = new CountingTranslationLoader;
        $translator = new TranslationTranslatorStub($loader, 'en');

        for ($index = 0; $index < 1000; ++$index) {
            $translator->setLocale("locale{$index}");
            $translator->get('messages.missing');
        }

        $this->assertSame([], $translator->loadedGroups());
        $this->assertSame(2000, $loader->loadCount);
        $this->assertSame(2000, $this->missingGroupCount($translator->missingGroups()));
    }

    public function testLinesAddedAfterAMissingGroupBecomeVisibleInCallOrder(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');

        $this->assertSame('messages.parent', $translator->get('messages.parent'));

        $translator->addLines(['messages.parent.child' => 'first'], 'en');
        $translator->addLines(['messages.parent' => 'replacement'], 'en');
        $translator->addLines(['messages.parent.child' => 'last'], 'en');

        $this->assertSame(['child' => 'last'], $translator->array('messages.parent'));
    }

    public function testPendingLinesRemainWhenLoadingFails(): void
    {
        $exception = new RuntimeException('Unable to load translations.');
        $attempts = 0;
        $loader = Double::for(Loader::class)->strict();
        $loader->expects('load')->with('en', '*', '*')->returns([]);
        $loader->expects('load')->times(2)->with('en', 'messages', '*')->resolves(
            static function () use (&$attempts, $exception): array {
                if (++$attempts === 1) {
                    throw $exception;
                }

                return ['file' => 'from file'];
            }
        );
        $translator = new TranslationTranslatorStub($loader, 'en');
        $translator->addLines(['messages.added' => 'registered'], 'en');

        $thrown = null;

        try {
            $translator->get('messages.added');
            $this->fail('Expected the loader exception to be thrown.');
        } catch (RuntimeException $thrownException) {
            $thrown = $thrownException;
        }

        $this->assertSame($exception, $thrown);
        $this->assertFalse($translator->missingGroups()?->has('*', 'messages', 'en'));
        $this->assertSame('from file', $translator->get('messages.file'));
        $this->assertSame('registered', $translator->get('messages.added'));
    }

    public function testSetLoadedClearsPendingLinesAndMissingGroups(): void
    {
        $translator = new TranslationTranslatorStub(new ArrayLoader, 'en');

        $translator->get('missing.value');
        $translator->addLines(['messages.added' => 'registered'], 'en');
        $translator->setLoaded([
            '*' => [
                'other' => [
                    'en' => [],
                ],
            ],
        ]);

        $this->assertNull($translator->missingGroups());
        $this->assertSame('messages.added', $translator->get('messages.added'));
    }

    public function testChoicePassesCallerReplacementsToMissingKeyCallback(): void
    {
        $loader = (new ArrayLoader)->addMessages('en', 'messages', [
            'greeting' => 'one|many',
        ]);
        $translator = new Translator($loader, 'cs');
        $translator->setFallback('en');
        $translator->determineLocalesUsing(static fn (): array => ['cs']);
        $selector = Double::for(MessageSelector::class)->passthru();
        $translator->setSelector($selector);
        $received = null;
        $translator->handleMissingKeysUsing(function (string $key, array $replace, ?string $locale, bool $fallback) use (&$received): string {
            $received = [$key, $replace, $locale, $fallback];

            return '{1} Hello :name|[2,*] Hello :name, you have :count messages';
        });

        $this->assertSame(
            'Hello Taylor, you have 3 messages',
            $translator->choice('messages.greeting', 3, ['name' => 'Taylor'])
        );
        $this->assertSame(
            ['messages.greeting', ['name' => 'Taylor'], 'en', true],
            $received
        );
        $selector->received('choose')->with('{1} Hello :name|[2,*] Hello :name, you have :count messages', 3, 'en')->times(1);
    }

    public function testChoicePreservesCallerCountForMissingKeyCallback(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $translator->setFallback('en');
        $received = null;
        $translator->handleMissingKeysUsing(function (string $key, array $replace) use (&$received): string {
            $received = $replace;

            return ':count item|:count items';
        });

        $this->assertSame('many items', $translator->choice('messages.items', 2, ['count' => 'many']));
        $this->assertSame(['count' => 'many'], $received);
    }

    public function testChoiceUsesTheCurrentLocaleWhenNoFallbackIsConfigured(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $receivedLocale = null;
        $translator->handleMissingKeysUsing(function (string $key, array $replace, ?string $locale) use (&$receivedLocale): string {
            $receivedLocale = $locale;

            return 'apple|apples';
        });

        $this->assertSame('apples', $translator->choice('messages.apples', 2));
        $this->assertSame('en', $receivedLocale);
    }

    public function testChoiceMethodProperlyLoadsAndRetrievesItemForAnInt(): void
    {
        $loader = (new ArrayLoader)->addMessages('en', 'messages', [
            'items' => '{0} none|{1} one|[2,*] :count items',
        ]);
        $translator = new Translator($loader, 'en');
        $selector = Double::for(MessageSelector::class)->passthru();
        $translator->setSelector($selector);

        $this->assertSame('one', $translator->choice('messages.items', 1));
        $this->assertSame('10 items', $translator->choice('messages.items', 10));

        $selector->received('choose')->times(2);
        $selector->received('choose')->with('{0} none|{1} one|[2,*] :count items', 1, 'en')->times(1);
        $selector->received('choose')->with('{0} none|{1} one|[2,*] :count items', 10, 'en')->times(1);
    }

    public function testChoiceMethodProperlyLoadsAndRetrievesItemForAFloat(): void
    {
        $loader = (new ArrayLoader)->addMessages('en', 'messages', [
            'items' => '[1,*] :count items',
        ]);
        $translator = new Translator($loader, 'en');
        $selector = Double::for(MessageSelector::class)->passthru();
        $translator->setSelector($selector);

        $this->assertSame('1.2 items', $translator->choice('messages.items', 1.2));
        $this->assertSame('2 items', $translator->choice('messages.items', 2.0));

        $selector->received('choose')->times(2);
        $selector->received('choose')->with('[1,*] :count items', 1.2, 'en')->times(1);
        $selector->received('choose')->with('[1,*] :count items', 2.0, 'en')->times(1);
    }

    public function testChoiceMethodProperlyCountsCollectionsAndLoadsAndRetrievesItem(): void
    {
        $loader = (new ArrayLoader)->addMessages('en', 'messages', [
            'items' => '{0} none|{1} one|[2,*] :count items',
        ]);
        $translator = new Translator($loader, 'en');
        $selector = Double::for(MessageSelector::class)->passthru();
        $translator->setSelector($selector);

        $this->assertSame('3 items', $translator->choice('messages.items', ['a', 'b', 'c']));
        $this->assertSame('3 items', $translator->choice('messages.items', new Collection(['a', 'b', 'c'])));

        $selector->received('choose')->times(2);
        $selector->received('choose')->times(2)->with('{0} none|{1} one|[2,*] :count items', 3, 'en');
    }

    public function testChoiceMethodProperlySelectsLocaleForChoose(): void
    {
        $loader = (new ArrayLoader)->addMessages('fr', 'messages', [
            'items' => '{0} aucun|{1} un|[2,*] :count éléments',
        ]);
        $translator = new Translator($loader, 'en');
        $translator->setFallback('fr');
        $selector = Double::for(MessageSelector::class)->strict();
        $selector->expects('choose')->with('{0} aucun|{1} un|[2,*] :count éléments', 2, 'fr')->returns(':count éléments');
        $translator->setSelector($selector);

        $this->assertSame('2 éléments', $translator->choice('messages.items', 2));

        $overrideLoader = (new ArrayLoader)
            ->addMessages('en', 'messages', ['items' => 'one|many'])
            ->addMessages('fr', 'messages', ['items' => 'un|plusieurs']);
        $overrideTranslator = new class($overrideLoader, 'en') extends Translator {
            /**
             * Return the caller's locale or default to French when omitted.
             */
            protected function localeForChoice(string $key, ?string $locale): ?string
            {
                return $locale ?? 'fr';
            }
        };

        $this->assertSame('un', $overrideTranslator->choice('messages.items', 0));
        $this->assertSame('many', $overrideTranslator->choice('messages.items', 0, [], 'en'));
    }

    public function testChoiceMethodUsesLocalesFromDetermineLocalesUsing(): void
    {
        $loader = (new ArrayLoader)->addMessages('fr', 'messages', [
            'items' => '{0} aucun|{1} un|[2,*] :count éléments',
        ]);
        $translator = new Translator($loader, 'fr_CA');
        $translator->setFallback('en');
        $translator->determineLocalesUsing(static fn (array $locales): array => array_merge($locales, ['fr']));
        $selector = Double::for(MessageSelector::class)->strict();
        $selector->expects('choose')->with('{0} aucun|{1} un|[2,*] :count éléments', 3, 'fr')->returns(':count éléments');
        $translator->setSelector($selector);

        $this->assertSame('3 éléments', $translator->choice('messages.items', 3));

        $reorderedLoader = (new ArrayLoader)
            ->addMessages('en', 'messages', ['items' => 'one|many'])
            ->addMessages('fr', 'messages', ['items' => 'un|plusieurs']);
        $reordered = new Translator($reorderedLoader, 'en');
        $reordered->determineLocalesUsing(static fn (): array => ['fr', 'en']);

        $this->assertSame('un', $reordered->choice('messages.items', 0));

        $jsonLoader = (new ArrayLoader)
            ->addMessages('en', '*', [
                'messages.items' => 'one|many',
                'messages.apples' => 'one apple|many apples',
            ])
            ->addMessages('fr', 'messages', ['items' => 'un|plusieurs']);
        $jsonTranslator = new Translator($jsonLoader, 'en');
        $jsonTranslator->determineLocalesUsing(static fn (): array => ['fr', 'en']);

        $this->assertSame('many', $jsonTranslator->choice('messages.items', 0));

        $jsonTranslator->setFallback('en');
        $jsonTranslator->determineLocalesUsing(static fn (array $locales): array => $locales);

        $this->assertSame('many apples', $jsonTranslator->choice('messages.apples', 0, locale: 'fr_CA'));

        $fallbackLoader = (new ArrayLoader)
            ->addMessages('fr', 'messages', ['items' => 'un|plusieurs'])
            ->addMessages('de', 'messages', ['items' => 'eins|viele']);
        $fallbackTranslator = new Translator($fallbackLoader, 'fr_CA');
        $fallbackTranslator->setFallback('en');
        $fallbackTranslator->determineLocalesUsing(
            static fn (array $locales): array => $locales[0] === 'fr_CA' ? ['fr_CA', 'fr', 'en'] : ['de']
        );

        $this->assertSame('un', $fallbackTranslator->choice('messages.items', 0));

        $keyEqualLoader = (new ArrayLoader)
            ->addMessages('es', 'messages', ['items' => 'messages.items'])
            ->addMessages('en', 'messages', ['items' => 'one|many']);
        $keyEqualTranslator = new Translator($keyEqualLoader, 'fr_CA');
        $keyEqualTranslator->setFallback('en');
        $keyEqualTranslator->determineLocalesUsing(static fn (): array => ['fr_CA', 'es', 'en']);
        $keyEqualTranslator->handleMissingKeysUsing(static fn (): string => 'fallback');

        $this->assertSame('messages.items', $keyEqualTranslator->choice('messages.items', 2));

        $emptyResolverTranslator = new Translator($reorderedLoader, 'fr');
        $emptyResolverTranslator->setFallback('en');
        $emptyResolverTranslator->determineLocalesUsing(static fn (): array => []);

        $this->assertSame('messages.items', $emptyResolverTranslator->choice('messages.items', 2));
    }

    public function testChoiceMethodProperlyUsesCustomCountReplacement(): void
    {
        $loader = (new ArrayLoader)->addMessages('en', '*', [
            ':count foos' => '{1} :count foos|[2,*] :count foos',
        ]);
        $translator = new Translator($loader, 'en');
        $selector = Double::for(MessageSelector::class)->passthru();
        $translator->setSelector($selector);

        $this->assertSame('1,234 foos', $translator->choice(':count foos', 1234, ['count' => '1,234']));

        $selector->received('choose')->times(1);
        $selector->received('choose')->with('{1} :count foos|[2,*] :count foos', 1234, 'en')->times(1);
    }

    public function testChoiceAppliesReplacementsOnceAfterSelectingThePluralForm(): void
    {
        $loader = (new ArrayLoader)->addMessages('en', 'messages', [
            'greeting' => '{1} Hello :name|[2,*] Hello :name',
            'replacement' => '{1} :first|[2,*] :first',
        ]);
        $translator = new Translator($loader, 'en');

        $this->assertSame(
            'Hello Taylor | Hypervel',
            $translator->choice('messages.greeting', 2, ['name' => 'Taylor | Hypervel'])
        );
        $this->assertSame(
            ':second',
            $translator->choice('messages.replacement', 2, ['first' => ':second', 'second' => 'replaced twice'])
        );
    }

    public function testChoiceRequiresAStringTranslation(): void
    {
        $loader = (new ArrayLoader)->addMessages('en', 'messages', ['items' => ['one', 'many']]);
        $translator = new Translator($loader, 'en');

        $this->expectExceptionObject(new InvalidArgumentException('Translation value for key [messages.items] must be a string, array given.'));

        $translator->choice('messages.items', 2);
    }

    public function testGetJson(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns(['foo' => 'one']);
        $this->assertSame('one', $translator->get('foo'));
    }

    public function testGetJsonPreservesFalseyValuesAndHasAgreement(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([
            'empty' => '',
            'zero' => '0',
            'items' => [],
        ]);

        $this->assertSame('', $translator->get('empty'));
        $this->assertSame('0', $translator->get('zero'));
        $this->assertSame([], $translator->get('items'));
        $this->assertTrue($translator->has('empty'));
        $this->assertTrue($translator->has('zero'));
        $this->assertTrue($translator->has('items'));
    }

    public function testNullJsonTranslationValueIsTreatedAsMissing(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->with(__DIR__ . '/en.json')->returns(true);
        $files->expects('get')->with(__DIR__ . '/en.json')->returns('{"untranslated":null}');
        $files->expects('exists')->with(__DIR__ . '/en/untranslated.php')->returns(false);

        $translator = new Translator(new FileLoader($files, __DIR__), 'en');

        $this->assertSame('untranslated', $translator->get('untranslated'));
        $this->assertFalse($translator->has('untranslated'));
    }

    public function testGetPreservesMixedArrayLeavesForJsonTranslations(): void
    {
        $object = new stdClass;
        $line = [
            'message' => 'Hello :name',
            7 => 42,
            'nested' => [
                'message' => 'Welcome :name',
                'float' => 1.5,
                'boolean' => false,
                'null' => null,
                'object' => $object,
            ],
        ];
        $expected = $line;
        $expected['message'] = 'Hello Taylor';
        $expected['nested']['message'] = 'Welcome Taylor';

        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns(['payload' => $line]);

        $this->assertSame($line, $translator->get('payload'));
        $result = $translator->get('payload', ['name' => 'Taylor']);
        $this->assertSame($expected, $result);
        $this->assertSame($object, $result['nested']['object']);
        $this->assertSame('Hello :name', $line['message']);
    }

    public function testGetPreservesMixedArrayLeavesForGroupedTranslations(): void
    {
        $object = new stdClass;
        $line = [
            'message' => 'Hello :name',
            7 => 42,
            'nested' => [
                'message' => 'Welcome :name',
                'float' => 1.5,
                'boolean' => false,
                'null' => null,
                'object' => $object,
            ],
        ];
        $expected = $line;
        $expected['message'] = 'Hello Taylor';
        $expected['nested']['message'] = 'Welcome Taylor';

        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'messages', '*')->returns(['payload' => $line]);

        $this->assertSame($line, $translator->get('messages.payload'));
        $result = $translator->get('messages.payload', ['name' => 'Taylor']);
        $this->assertSame($expected, $result);
        $this->assertSame($object, $result['nested']['object']);
        $this->assertSame('Hello :name', $line['message']);
    }

    public function testGetJsonReplaces(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns(['foo :i:c :u' => 'bar :i:c :u']);
        $this->assertSame('bar onetwo three', $translator->get('foo :i:c :u', ['i' => 'one', 'c' => 'two', 'u' => 'three']));
    }

    public function testGetJsonHasAtomicReplacements(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns(['Hello :foo!' => 'Hello :foo!']);
        $this->assertSame('Hello baz:bar!', $translator->get('Hello :foo!', ['foo' => 'baz:bar', 'bar' => 'abcdef']));
    }

    public function testGetJsonReplacesForAssociativeInput(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns(['foo :i :c' => 'bar :i :c']);
        $this->assertSame('bar eye see', $translator->get('foo :i :c', ['i' => 'eye', 'c' => 'see']));
    }

    public function testGetJsonPreservesOrder(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns(['to :name I give :greeting' => ':greeting :name']);
        $this->assertSame('Greetings David', $translator->get('to :name I give :greeting', ['name' => 'David', 'greeting' => 'Greetings']));
    }

    public function testGetJsonForNonExistingJsonKeyLooksForRegularKeys(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'foo', '*')->returns(['bar' => 'one']);
        $this->assertSame('one', $translator->get('foo.bar'));
    }

    public function testGetJsonForNonExistingJsonKeyLooksForRegularKeysAndReplace(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'foo', '*')->returns(['bar' => 'one :message']);
        $this->assertSame('one two', $translator->get('foo.bar', ['message' => 'two']));
    }

    public function testGetJsonForNonExistingReturnsSameKey(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'Foo that bar', '*')->returns([]);
        $this->assertSame('Foo that bar', $translator->get('Foo that bar'));
    }

    public function testGetJsonForNonExistingReturnsSameKeyAndReplaces(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'foo :message', '*')->returns([]);
        $this->assertSame('foo baz', $translator->get('foo :message', ['message' => 'baz']));
    }

    public function testEmptyFallbacks(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'foo :message', '*')->returns([]);
        $this->assertSame('foo ', $translator->get('foo :message', ['message' => null]));
    }

    public function testGetJsonReplacesWithStringable(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()
            ->expects('load')
            ->with('en', '*', '*')
            ->returns(['test' => 'the date is :date']);

        $date = CarbonImmutable::createFromTimestamp(0);

        $this->assertSame(
            'the date is 1970-01-01 00:00:00',
            $translator->get('test', ['date' => $date])
        );

        $translator->stringable(function (CarbonImmutable $carbon) {
            return $carbon->format('jS M Y');
        });
        $this->assertSame(
            'the date is 1st Jan 1970',
            $translator->get('test', ['date' => $date])
        );
    }

    public function testGetJsonReplacesWithRegisteredStringableClass(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()
            ->expects('load')
            ->with('en', '*', '*')
            ->returns(['test' => 'the date is :date']);

        $translator->stringable(
            CarbonImmutable::class,
            fn (CarbonImmutable $carbon): string => $carbon->format('jS M Y')
        );

        $this->assertSame(
            'the date is 1st Jan 1970',
            $translator->get('test', ['date' => CarbonImmutable::createFromTimestamp(0)])
        );
    }

    public function testStringableClassRequiresAHandler(): void
    {
        $translator = new Translator($this->getLoader(), 'en');

        $this->expectException(InvalidArgumentException::class);

        $translator->stringable(CarbonImmutable::class);
    }

    public function testStringableRejectsCallableArrays(): void
    {
        $translator = new Translator($this->getLoader(), 'en');

        $this->expectException(TypeError::class);

        $translator->stringable([$translator, 'get']);
    }

    public function testStringableRejectsInvokableObjects(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $stringable = new class {
            public function __invoke(): string
            {
                return 'formatted';
            }
        };

        $this->expectException(TypeError::class);

        $translator->stringable($stringable);
    }

    public function testGetJsonReplacesWithEnums(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->getLoader()
            ->expects('load')
            ->with('en', '*', '*')
            ->returns([
                'string_backed_enum' => 'The release shipped in :month 2025',
                'int_backed_enum' => 'Stay tuned for version :version',
                'unit_enum' => ':person gets excited about every new release',
            ]);

        $this->assertSame(
            'The release shipped in February 2025',
            $translator->get('string_backed_enum', ['month' => Baz::February])
        );

        $this->assertSame(
            'Stay tuned for version 13',
            $translator->get('int_backed_enum', ['version' => Bar::Thirteen])
        );

        $this->assertSame(
            'Hosni gets excited about every new release',
            $translator->get('unit_enum', ['person' => Foo::Hosni])
        );
    }

    public function testTagReplacements(): void
    {
        $translator = new Translator($this->getLoader(), 'en');

        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'We have some nice <docs-link>documentation</docs-link>', '*')->returns([]);

        $this->assertSame(
            'We have some nice <a href="https://hypervel.org/docs">documentation</a>',
            $translator->get(
                'We have some nice <docs-link>documentation</docs-link>',
                [
                    'docs-link' => fn ($children) => "<a href=\"https://hypervel.org/docs\">{$children}</a>",
                ]
            )
        );
    }

    public function testTagReplacementsHandleMultipleOfSameTag(): void
    {
        $translator = new Translator($this->getLoader(), 'en');

        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', '<bold-this>bold</bold-this> something else <bold-this>also bold</bold-this>', '*')->returns([]);

        $this->assertSame(
            '<b>bold</b> something else <b>also bold</b>',
            $translator->get(
                '<bold-this>bold</bold-this> something else <bold-this>also bold</bold-this>',
                [
                    'bold-this' => fn ($children) => "<b>{$children}</b>",
                ]
            )
        );
    }

    public function testFilteredLocaleKeepsTheFallbackAndItsOriginalCallbackIndex(): void
    {
        $loader = (new ArrayLoader)
            ->addMessages('0', 'labels', ['name' => 'Zero'])
            ->addMessages('en', 'labels', ['name' => 'Name']);
        $translator = new Translator($loader, '0');
        $translator->setFallback('en');

        $this->assertSame('Name', $translator->get('labels.name'));
        $this->assertSame('Zero', $translator->get('labels.name', fallback: false));

        $translator->determineLocalesUsing(function (array $locales): array {
            $this->assertSame([1 => 'en'], $locales);

            return ['0'];
        });

        $this->assertSame('Zero', $translator->get('labels.name'));
    }

    public function testDetermineLocalesUsingMethod(): void
    {
        $translator = new Translator($this->getLoader(), 'en');
        $translator->determineLocalesUsing(function ($locales) {
            $this->assertSame(['en'], $locales);

            return ['en', 'lz'];
        });
        $translator->getLoader()->expects('load')->with('en', '*', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('en', 'foo', '*')->returns([]);
        $translator->getLoader()->expects('load')->with('lz', 'foo', '*')->returns([]);
        $this->assertSame('foo', $translator->get('foo'));
    }

    public function testConfiguredInvalidLocaleIsRejectedBeforeFilesystemAccess(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->never();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid characters present in locale.');

        new Translator(new FileLoader($files, __DIR__), '.');
    }

    public function testExplicitInvalidLocaleIsRejectedBeforeFilesystemAccess(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->never();
        $translator = new Translator(new FileLoader($files, __DIR__), 'en');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid characters present in locale.');

        $translator->get('messages.welcome', [], 'en/US');
    }

    public function testInvalidFallbackLocaleIsRejectedBeforeItsFilesystemAccess(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->never();
        $translator = new Translator(new FileLoader($files, __DIR__), 'en');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid characters present in locale.');

        $translator->setFallback('../fr');
    }

    public function testInvalidLocaleFromResolverIsRejectedBeforeItsFilesystemAccess(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->with(__DIR__ . '/en.json')->returns(false);
        $translator = new Translator(new FileLoader($files, __DIR__), 'en');
        $translator->determineLocalesUsing(static fn (array $locales): array => ['en\US']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid characters present in locale.');

        $translator->get('messages.welcome');
    }

    public function testLocaleSettersRejectInvalidLocaleImmediately(): void
    {
        $loader = Double::for(Loader::class)->strict();
        $loader->expects('load')->never();
        $translator = new Translator($loader, 'en');

        foreach (['setLocale', 'setBaseLocale'] as $method) {
            try {
                $translator->{$method}('..');
                $this->fail("Expected {$method} to reject the invalid locale.");
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Invalid characters present in locale.', $exception->getMessage());
            }
        }
    }

    public function testMissingKeyCallbackDoesNotRecurse(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $calls = 0;

        $translator->handleMissingKeysUsing(function (string $key) use ($translator, &$calls): string {
            ++$calls;

            return 'handled:' . $translator->get($key);
        });

        $this->assertSame('handled:messages.missing', $translator->get('messages.missing'));
        $this->assertSame(1, $calls);
    }

    public function testGetPassesCallerReplacementsToMissingKeyCallback(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $received = null;
        $translator->handleMissingKeysUsing(function (string $key, array $replace, ?string $locale, bool $fallback) use (&$received): string {
            $received = [$key, $replace, $locale, $fallback];

            return 'Hello :name';
        });

        $this->assertSame('Hello Taylor', $translator->get('messages.greeting', ['name' => 'Taylor'], 'fr', false));
        $this->assertSame(
            ['messages.greeting', ['name' => 'Taylor'], 'fr', false],
            $received
        );
    }

    public function testFlushStateClearsMacros(): void
    {
        new TranslationTranslatorStub(new ArrayLoader, 'en');
        $nextTranslatorId = TranslationTranslatorStub::nextTranslatorId();
        Translator::macro('translationStaticStateProbe', static fn (): string => 'ok');

        $this->assertTrue(Translator::hasMacro('translationStaticStateProbe'));

        Translator::flushState();

        $this->assertFalse(Translator::hasMacro('translationStaticStateProbe'));
        $this->assertSame($nextTranslatorId, TranslationTranslatorStub::nextTranslatorId());
    }

    public function testDoubleUnderscoreHelperReturnsNullWhenKeyIsNull(): void
    {
        $this->assertNull(__(null));
    }

    protected function getLoader(): Loader
    {
        return Double::for(Loader::class)->strict();
    }

    protected function missingGroupCount(?MissingTranslationGroups $missingTranslationGroups): int
    {
        if ($missingTranslationGroups === null) {
            return 0;
        }

        $groups = (new ReflectionProperty(MissingTranslationGroups::class, 'groups'))
            ->getValue($missingTranslationGroups);

        return array_sum(array_map(
            static fn (array $namespaceGroups): int => array_sum(array_map('count', $namespaceGroups)),
            $groups
        ));
    }
}

class TranslationTranslatorStub extends Translator
{
    public function loadedGroups(): array
    {
        return $this->loaded;
    }

    public function missingGroups(): ?MissingTranslationGroups
    {
        return $this->missingTranslationGroups();
    }

    public static function nextTranslatorId(): int
    {
        return self::$nextTranslatorId;
    }
}

class CountingTranslationLoader extends ArrayLoader
{
    public int $loadCount = 0;

    public function load(string $locale, string $group, ?string $namespace = null): array
    {
        ++$this->loadCount;

        return parent::load($locale, $group, $namespace);
    }
}
