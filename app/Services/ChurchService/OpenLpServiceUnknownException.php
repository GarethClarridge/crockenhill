<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The file does not say which service it belongs to, so nothing was saved and
 * the person uploading it must choose. Unattended uploads get a 422.
 */
class OpenLpServiceUnknownException extends ValidationException
{
    public string $date = '';

    public static function forDate(string $date): self
    {
        $validator = Validator::make([], []);
        $validator->errors()->add(
            'service',
            'The filename does not say which service this is. Upload it through Add to service on the website and choose the service there.',
        );

        $exception = new self($validator);
        $exception->date = $date;

        return $exception;
    }
}
