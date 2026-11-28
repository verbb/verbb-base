<?php
namespace verbb\base\api;

use yii\base\UserException;

/**
 * An error a plugin's data API returns as JSON, with its stable code, HTTP status, any field errors keyed
 * by field, and how long to wait before trying again.
 */
class ApiException extends UserException
{
    // Public Methods
    // =========================================================================

    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus = 400,
        public readonly array $fieldErrors = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
