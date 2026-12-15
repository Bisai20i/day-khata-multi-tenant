<?php

namespace App\Support\Cbms;

/**
 * What IRD (or the simulator) said about one document.
 *
 * IRD answers with a bare integer. Code maps:
 *  - both endpoints: 200 success, 100 credentials mismatch.
 *  - bill: 101 = already exists (needs review).
 *  - billreturn: 101 and 105 = referenced bill is missing (needs review).
 *  - 102-104 (and anything unknown) = failure.
 */
final readonly class CbmsResult
{
    public const OUTCOME_SUCCESS = 'Success';

    public const OUTCOME_DUPLICATE = 'Duplicate';

    public const OUTCOME_CREDENTIALS_MISMATCH = 'CredentialsMismatch';

    public const OUTCOME_FAILED = 'Failed';

    public const OUTCOME_UNREACHABLE = 'Unreachable';

    public const OUTCOME_NEEDS_REVIEW = 'NeedsReview';

    public const DOCUMENT_BILL = 'bill';

    public const DOCUMENT_BILL_RETURN = 'billreturn';

    public const MAX_RAW_BODY_LENGTH = 2000;

    public ?int $code;

    public string $outcome;

    public string $rawBody;

    public ?int $httpStatus;

    public function __construct(?int $code, string $outcome, string $rawBody = '', ?int $httpStatus = null)
    {
        $this->code = $code;
        $this->outcome = $outcome;
        $this->rawBody = mb_strcut($rawBody, 0, self::MAX_RAW_BODY_LENGTH);
        $this->httpStatus = $httpStatus;
    }

    /**
     * @param  string  $documentType  'bill' or 'billreturn'
     */
    public static function fromCode(int $code, string $documentType, string $rawBody = '', ?int $httpStatus = null): self
    {
        $isReturn = $documentType === self::DOCUMENT_BILL_RETURN;

        $outcome = match (true) {
            $code === 200 => self::OUTCOME_SUCCESS,
            $code === 100 => self::OUTCOME_CREDENTIALS_MISMATCH,
            $code === 101 => self::OUTCOME_NEEDS_REVIEW,
            $isReturn && $code === 105 => self::OUTCOME_NEEDS_REVIEW,
            default => self::OUTCOME_FAILED,
        };

        return new self($code, $outcome, $rawBody !== '' ? $rawBody : (string) $code, $httpStatus);
    }

    /**
     * The endpoint could not be reached (timeout, DNS, TLS, connection refused).
     */
    public static function unreachable(string $message = '', ?int $httpStatus = null): self
    {
        return new self(null, self::OUTCOME_UNREACHABLE, $message, $httpStatus);
    }

    /**
     * IRD answered but the body was not a recognisable integer code.
     */
    public static function failed(string $rawBody = '', ?int $httpStatus = null): self
    {
        return new self(null, self::OUTCOME_FAILED, $rawBody, $httpStatus);
    }

    public function isSuccess(): bool
    {
        return $this->outcome === self::OUTCOME_SUCCESS;
    }

    public function needsReview(): bool
    {
        return in_array($this->outcome, [self::OUTCOME_NEEDS_REVIEW, self::OUTCOME_DUPLICATE], true);
    }

    /**
     * Only transport problems are worth retrying automatically; every IRD
     * answer (including failures) is final until a person intervenes.
     */
    public function shouldRetry(): bool
    {
        return $this->outcome === self::OUTCOME_UNREACHABLE;
    }
}
