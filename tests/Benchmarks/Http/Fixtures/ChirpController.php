<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Http\Fixtures;

use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Chirp;

use function max;

/**
 * Keep index and show identical to the public chirps workload.
 */
class ChirpController
{
    /**
     * Return a page of chirps with their authors.
     */
    public function index(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->input('page', 1));
        $chirps = Chirp::query()->with('author')->orderByDesc('id')->paginate(50, ['*'], 'page', $page);

        return response()->json($chirps)->header('Vary', 'Accept-Encoding');
    }

    /**
     * Return one chirp with its author.
     */
    public function show(int $id): JsonResponse
    {
        $chirp = Chirp::query()->with('author')->find($id);

        return response()->json($chirp ?? ['message' => 'Not found'], $chirp ? 200 : 404)
            ->header('Vary', 'Accept-Encoding');
    }

    /**
     * Look up a chirp in the controller without loading its author.
     */
    public function find(int $id): JsonResponse
    {
        return response()->json(Chirp::query()->findOrFail($id));
    }

    /**
     * Return the same chirp using implicit model binding.
     */
    public function bound(Chirp $chirp): JsonResponse
    {
        return response()->json($chirp);
    }
}
