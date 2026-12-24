<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Service;

/**
 * TackQuote refused or could not take a quote request (lane n10 G4).
 *
 * `status` is TackQuote's HTTP status, 0 when no answer arrived. The message is TackQuote's
 * own text, and shopperMessage() decides whether a shopper may see it: only a 400 or 422
 * names a field the shopper can fix (for example the seller's registration policy). Every
 * other failure (no answer, 401, 403, 404, 5xx) shows the storefront's one fixed line, so a
 * key, plan or server message never reaches a shopper.
 */
class QuoteRequestRejectedException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** TackQuote's message when the shopper can act on it, otherwise null. */
    public function shopperMessage(): ?string
    {
        return ($this->status === 400 || $this->status === 422) && $this->getMessage() !== '' ? $this->getMessage() : null;
    }
}
