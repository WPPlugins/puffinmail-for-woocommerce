<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/** A failed PuffinMail API call. */
class Api_Error {
	/** @var string */
	public $code;
	/** @var string */
	public $message;
	/** @var int HTTP status, 0 for network errors. */
	public $status;
	/** @var int Seconds from a Retry-After header, 0 if none. */
	public $retry_after;

	public function __construct( string $code, string $message, int $status, int $retry_after = 0 ) {
		$this->code        = $code;
		$this->message     = $message;
		$this->status      = $status;
		$this->retry_after = $retry_after;
	}

	/** Network errors, rate limits and server errors are worth retrying; other 4xx responses are not. */
	public function retryable(): bool {
		return 0 === $this->status || 429 === $this->status || 408 === $this->status || $this->status >= 500;
	}

	/** The API key was revoked or is wrong. */
	public function unauthorized(): bool {
		return 401 === $this->status;
	}

	public function __toString(): string {
		return $this->status ? sprintf( '%s (HTTP %d)', $this->message, $this->status ) : $this->message;
	}
}
