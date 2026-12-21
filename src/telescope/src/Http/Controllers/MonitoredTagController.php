<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Http\Controllers;

use Hypervel\Http\Request;
use Hypervel\Telescope\Contracts\EntriesRepository;

class MonitoredTagController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected EntriesRepository $entries
    ) {
    }

    /**
     * Get all of the tags being monitored.
     *
     * @return array{tags: array<int, string>}
     */
    public function index(): array
    {
        return [
            'tags' => $this->entries->monitoring(),
        ];
    }

    /**
     * Begin monitoring the given tag.
     *
     * @return array{success: true}
     */
    public function store(Request $request): array
    {
        $this->entries->monitor([$request->input('tag')]);

        return [
            'success' => true,
        ];
    }

    /**
     * Stop monitoring the given tag.
     *
     * @return array{success: true}
     */
    public function destroy(Request $request): array
    {
        $this->entries->stopMonitoring([$request->input('tag')]);

        return [
            'success' => true,
        ];
    }
}
