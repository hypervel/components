#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Coroutine\Waiter;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\FileLoader;
use Hypervel\Translation\Translator;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$loader = (new ArrayLoader)
    ->addMessages('en', 'pagination', ['previous' => 'Previous', 'next' => 'Next'])
    ->addMessages('en', 'validation', [
        'required' => 'The :attribute field is required.',
        'custom' => ['name' => ['required' => 'Enter a name.']],
        'email.required' => 'Enter your email.',
    ])
    ->addMessages('en', 'actions', ['save' => 'Save'], 'editor');

$translator = new Translator($loader, 'en');
$translator->setFallback('en');
Container::getInstance()->instance('translator', $translator);

$small = new LengthAwarePaginator([], 200, 50, 2, ['path' => 'https://example.org/chirps']);
$middle = new LengthAwarePaginator([], 1000, 10, 50, ['path' => '/feed?sort=id']);
$filtered = (clone $middle)->appends(['filter' => ['status' => 'open', 'title' => 'First post']])->fragment('feed');
$custom = new class([], 200, 50, 2) extends LengthAwarePaginator {
};

$model = new class extends Model {
    public bool $timestamps = false;
};
$model->setRawAttributes(['id' => 6, 'name' => 'Ada']);
$cursor = new Cursor(['id' => 5]);
$items = [$model, $model];
$options = ['parameters' => ['id']];
$cursorPage = new CursorPaginator($items, 1, $cursor, $options);

$scenarios = [];
foreach ([
    'page-small' => $small,
    'page-middle' => $middle,
    'page-filtered' => $filtered,
    'page-subclass' => $custom,
    'cursor-page' => $cursorPage,
    'cursor-empty' => new CursorPaginator([], 1),
    'cursor-subclass' => new class($items, 1, $cursor, $options) extends CursorPaginator {
    },
] as $name => $paginator) {
    $scenarios[$name] = static function (int $operations) use ($paginator): void {
        for ($index = 0; $index < $operations; ++$index) {
            $paginator->toArray();
        }
    };
}

foreach (['plain' => $middle, 'filtered' => $filtered] as $name => $paginator) {
    $scenarios["url-{$name}"] = static function (int $operations) use ($paginator): void {
        for ($index = 0; $index < $operations; ++$index) {
            $paginator->url(3);
        }
    };
    $scenarios["range-{$name}"] = static function (int $operations) use ($paginator): void {
        for ($index = 0; $index < $operations; ++$index) {
            $paginator->getUrlRange(1, 10);
        }
    };
}

$scenarios['cursor-url'] = static function (int $operations) use ($cursorPage, $cursor): void {
    for ($index = 0; $index < $operations; ++$index) {
        $cursorPage->url($cursor);
    }
};

// A page of 15 with one more row fetched, built as a query builds it. The cursor keys are a date and the id.
$dated = new class extends Model {
    public bool $timestamps = false;

    protected array $casts = ['created_at' => 'datetime'];

    protected ?string $dateFormat = 'Y-m-d H:i:s';
};
$rows = array_map(
    static fn (int $id): Model => $dated->newFromBuilder(['id' => $id, 'name' => 'Ada', 'created_at' => '2026-01-01 00:00:00']),
    range(1, 16),
);
$pageCursor = new Cursor(['created_at' => '2026-01-01 00:00:00', 'id' => 0]);
$pageOptions = ['parameters' => ['created_at', 'id']];

$scenarios['cursor-build-15'] = static function (int $operations) use ($rows, $pageCursor, $pageOptions): void {
    for ($index = 0; $index < $operations; ++$index) {
        new CursorPaginator($rows, 15, $pageCursor, $pageOptions);
    }
};

$scenarios['cursor-build-read-15'] = static function (int $operations) use ($rows, $pageCursor, $pageOptions): void {
    for ($index = 0; $index < $operations; ++$index) {
        $page = new CursorPaginator($rows, 15, $pageCursor, $pageOptions);
        $page->nextCursor();
        $page->previousCursor();
    }
};

$scenarios['cursor-build-through-15'] = static function (int $operations) use ($rows, $pageCursor, $pageOptions): void {
    for ($index = 0; $index < $operations; ++$index) {
        $page = (new CursorPaginator($rows, 15, $pageCursor, $pageOptions))
            ->through(static fn (Model $row): array => ['id' => $row->getKey()]);
        $page->nextCursor();
        $page->previousCursor();
    }
};

$scenarios['links'] = static function (int $operations) use ($middle): void {
    for ($index = 0; $index < $operations; ++$index) {
        $middle->linkCollection();
    }
};

foreach ([
    'label' => ['pagination.next', [], null],
    'required' => ['validation.required', [], null],
    'replacement' => ['validation.required', ['attribute' => 'name'], null],
    'fallback' => ['validation.required', [], 'fr'],
    'namespaced' => ['editor::actions.save', [], null],
    'nested' => ['validation.custom.name.required', [], null],
    'literal' => ['validation.email.required', [], null],
    'missing' => ['absent.message', [], null],
] as $name => [$key, $replace, $locale]) {
    $scenarios["translate-{$name}"] = static function (int $operations) use ($key, $replace, $locale): void {
        for ($index = 0; $index < $operations; ++$index) {
            __($key, $replace, $locale);
        }
    };
}

$langPath = sys_get_temp_dir() . '/hypervel-translation-benchmark-' . getmypid();
try {
    mkdir($langPath . '/app/en', 0777, true);
    mkdir($langPath . '/framework');
    file_put_contents($langPath . '/app/en/messages.php', "<?php return ['hello' => 'Hello'];");

    $fileTranslator = new Translator(new FileLoader(new Filesystem, [$langPath . '/framework', $langPath . '/app']), 'en');
    $fileTranslator->setFallback('en');
    if ($fileTranslator->get('messages.hello') !== 'Hello' || $fileTranslator->get('Welcome back 1') !== 'Welcome back 1') {
        throw new RuntimeException('Unexpected file translation result.');
    }

    $waiter = new Waiter;
    foreach ([
        'coroutine' => [],
        'first' => ['messages.hello'],
        'untranslated' => array_map(static fn (int $number): string => "Welcome back {$number}", range(1, 20)),
    ] as $name => $keys) {
        $translate = static function () use ($fileTranslator, $keys): void {
            foreach ($keys as $key) {
                $fileTranslator->get($key);
            }
        };
        $scenarios["files-{$name}"] = static function (int $operations) use ($waiter, $translate): void {
            for ($index = 0; $index < $operations; ++$index) {
                $waiter->wait($translate);
            }
        };
    }

    MicroBenchmark::run($scenarios);
} finally {
    (new Filesystem)->deleteDirectory($langPath);
}
