<?php

namespace App\Services\ModuleCreator;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A refused Module Creator or review action, rendered as {success:false, code, message}. */
class ModuleCreatorException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public static function forbidden(string $permission): self
    {
        return new self('forbidden', "You need the '{$permission}' permission for this action.", 403, ['required_permission' => $permission]);
    }

    public function render(): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra, $this->status);
    }
}
