<?php

declare(strict_types=1);

use Hypervel\Http\Testing\FileFactory;
use Hypervel\Image\Drivers\GdDriver;
use Hypervel\Image\ImagePipeline;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Process;

use function Hypervel\Coroutine\run;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$case = $argv[1];

$encode = static function (?string $format): void {
    // A palette image does not start GD's color reduction threads.
    $image = imagecreate(10, 10);
    imagecolorallocate($image, 0, 0, 0);
    ob_start();
    imagegif($image);

    $pipeline = new ImagePipeline;
    $pipeline->output->format = $format;
    (new GdDriver)->process(ob_get_clean(), $pipeline);
};

if ($case === 'existing-callback') {
    run(static function () use ($encode): void {
        $handled = new Channel(1);
        Process::signal(SIGCHLD, static fn () => $handled->push(true));

        $encode('gif');
        Process::kill(getmypid(), SIGCHLD);

        echo $handled->pop(2.0) === true ? 'handled' : 'lost';
        Process::signal(SIGCHLD, null);
    });

    return;
}

if ($case === 'restricted-status') {
    ini_set('open_basedir', dirname(__DIR__, 3));
    set_error_handler(static fn (int $level, string $message): bool => (error_reporting() & $level) !== 0
        ? throw new ErrorException($message, 0, $level)
        : false);

    run(static fn () => $encode('gif'));

    echo 'encoded';

    return;
}

run(static function () use ($case, $encode): void {
    match ($case) {
        'converted' => $encode('gif'),
        'original-format' => $encode(null),
        'fake-upload' => (new FileFactory)->image('test.gif'),
    };

    // A thread that takes the signal wins only some of the time, so stop several children.
    for ($stopped = 0; $stopped < 30; ++$stopped) {
        $closed = new Channel(1);
        $waiter = Coroutine::create(static function () use ($closed): void {
            $process = proc_open(['sleep', '10'], [], $pipes);
            proc_terminate($process, SIGKILL);
            proc_close($process);
            $closed->push(true);
        });

        if ($closed->pop(1.0) === false) {
            Coroutine::cancel($waiter);

            break;
        }
    }

    echo $stopped;
});
