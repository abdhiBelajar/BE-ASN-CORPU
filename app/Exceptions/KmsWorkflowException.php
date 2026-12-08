<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Exception domain untuk pelanggaran aturan transisi atau prasyarat workflow KMS.
 */
class KmsWorkflowException extends RuntimeException
{
    public function __construct(
        string $message,
        protected int $statusCode = 409,
    ) {
        parent::__construct($message, $statusCode);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $this->getMessage(),
        ], $this->statusCode);
    }
}
