<?php

namespace Packstub\Agents\Exceptions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\AiException;
use RuntimeException;
use Throwable;

/**
 * What stands in for a provider's exception wherever it is reported, logged or stored: the provider's response
 * body may hold a piece of the key, so only the class and the HTTP status survive. Errors of our own code pass.
 */
final class AgentProviderFailure extends RuntimeException
{
    private function __construct(string $message, private readonly string $class, private readonly ?int $status)
    {
        parent::__construct($message);
    }

    public static function from(Throwable $e): Throwable
    {
        if (! $e instanceof AiException && ! $e instanceof RequestException && ! $e instanceof ConnectionException) {
            return $e;
        }

        $status = $e instanceof RequestException ? $e->response->status() : null;

        return new self(class_basename($e).($status !== null ? ' (HTTP '.$status.')' : ''), $e::class, $status);
    }

    /** @return array{class: string, status: int|null} */
    public function context(): array
    {
        return ['class' => $this->class, 'status' => $this->status];
    }
}
