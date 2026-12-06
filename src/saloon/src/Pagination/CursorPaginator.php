<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Pagination;

use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Support\Attributes\Unsupported;
use LogicException;
use Throwable;

use function hash;
use function serialize;

/**
 * @template TItem
 * @extends Paginator<TItem>
 */
abstract class CursorPaginator extends Paginator
{
    /**
     * The cursor query parameter.
     */
    protected string $cursorName = 'cursor';

    /**
     * The per-page limit query parameter.
     */
    protected string $perPageName = 'per_page';

    /**
     * Whether page checksums include the provider's continuation, so a repeated checksum repeats an earlier request.
     */
    protected bool $checksumIncludesContinuation = true;

    /**
     * Apply cursor pagination to the request.
     *
     * @param Request<mixed> $request
     * @return Request<mixed>
     */
    protected function applyPagination(Request $request): Request
    {
        if ($this->currentResponse instanceof Response) {
            $request->withQueryParameters([$this->cursorName => $this->getNextCursor($this->currentResponse)]);
        }

        if ($this->perPageLimit !== null) {
            $request->withQueryParameters([$this->perPageName => $this->perPageLimit]);
        }

        return $request;
    }

    /**
     * Compare page contents together with the provider's continuation cursor.
     *
     * @param Response<mixed> $response
     */
    protected function getPageChecksum(Response $response): string
    {
        $lastPage = $this->isLastPage($response);

        return hash('xxh128', serialize([
            $this->getBodyChecksum($response),
            $lastPage,
            $lastPage ? null : $this->getNextCursor($response),
        ]));
    }

    /**
     * Get the next cursor.
     *
     * The default query encoding omits null and encodes booleans as 1/0;
     * override applyPagination() when the API requires another encoding.
     *
     * @param Response<mixed> $response
     */
    abstract protected function getNextCursor(Response $response): bool|float|int|string|null;

    /**
     * Reject pooled cursor pagination because later cursors depend on earlier responses.
     *
     * @param null|callable(Response<mixed>, int): void $responseHandler
     * @param null|callable(Throwable, int): void $exceptionHandler
     * @return array<int, Response<mixed>>
     */
    #[Unsupported('Iterate over the paginator sequentially; each cursor depends on the previous response.')]
    public function pool(
        int $concurrency = 5,
        ?callable $responseHandler = null,
        ?callable $exceptionHandler = null,
    ): array {
        throw new LogicException('Cursor pagination must be processed sequentially because each cursor comes from the previous response.');
    }
}
