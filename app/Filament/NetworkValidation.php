<?php

namespace App\Filament;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

trait NetworkValidation
{
    protected function saveNetworkRecord(Closure $callback): Model
    {
        try {
            return $callback();
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors['data.'.$field] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }
    }
}
