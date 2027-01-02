<?php declare(strict_types=1);

namespace TackQuote\TackQuote\Service;

/**
 * TackQuote refused or could not take a quote request (lane n10 G4).
 *
 * `status` is TackQuote's HTTP status, 0 when no answer arrived. The message is TackQuote's own
 * text, for the log. `fields` are the paths of the fields it refuses, such as "lineItems.0.name";
 * empty when the message is a sentence written for people.
 */
class QuoteRequestRejectedException extends \RuntimeException
{
    /**
     * The names of the form's fields, by the first part of their path: as the API-key route calls
     * them, then as the public widget endpoint does.
     */
    private const LABELS = [
        'firstName' => 'tackQuote.form.firstName',
        'lastName' => 'tackQuote.form.lastName',
        'companyName' => 'tackQuote.form.company',
        'company' => 'tackQuote.form.company',
        'note' => 'tackQuote.form.message',
        'message' => 'tackQuote.form.message',
        'customFields' => 'tackQuote.form.details',
    ];

    /** One sentence for each of the seller's own questions, each with the seller's name for it. */
    private const ABOUT_A_QUESTION = '/ (?:is required|must be (?:accepted|a number|a valid date|an email address|a phone number'
        . '|255 characters or fewer|one of: [^\r\n]+))\.$/';

    /** @param list<string> $fields */
    public function __construct(
        string $message,
        public readonly int $status,
        ?\Throwable $previous = null,
        public readonly array $fields = [],
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** Whether the answer is about what the shopper typed. */
    public function isAboutTheRequest(): bool
    {
        return $this->status === 400 || $this->status === 422;
    }

    /**
     * The one line a shopper reads. TackQuote's text is never shown as it is, except a sentence
     * about the seller's own questions ("Industry is required."). What it refuses is said in the
     * shop's words: the email, or the names of the fields. Anything else, a key or plan message
     * too, is the shop's one general line.
     *
     * @param \Closure(string, array<string, string>): string $trans
     */
    public function shopperMessage(\Closure $trans): string
    {
        $unavailable = $trans('tackQuote.message.unavailable', []);
        if (!$this->isAboutTheRequest()) {
            return $unavailable;
        }

        $fields = array_map(static fn (string $path): string => explode('.', $path)[0], $this->fields);
        if (array_intersect(['buyerEmail', 'email'], $fields) !== []) {
            return $trans('tackQuote.message.emailInvalid', []);
        }
        $labels = array_unique(array_values(array_intersect_key(self::LABELS, array_flip($fields))));
        if ($labels !== []) {
            $names = array_map(static fn (string $label): string => $trans($label, []), $labels);

            return $trans('tackQuote.message.checkFields', ['%fields%' => implode(', ', $names)]);
        }

        $message = trim($this->getMessage());
        if ($fields !== [] || \strlen($message) > 1000) {
            return $unavailable;
        }
        if (str_starts_with($message, 'A company name is required to register')) {
            return $trans('tackQuote.message.companyOnly', []);
        }
        if (str_starts_with($message, 'Please register with your company email address.')) {
            return $trans('tackQuote.message.workEmail', []);
        }

        return preg_match(self::ABOUT_A_QUESTION, $message) === 1 ? $message : $unavailable;
    }
}
