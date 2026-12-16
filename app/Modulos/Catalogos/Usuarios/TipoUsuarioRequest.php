<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * descripcion: clave técnica del rol (ADMINISTRADOR, CONSULTA…). Solo se captura en el alta; la usan la
 * autenticación y la autorización, así que en la edición no se acepta un valor distinto.
 * nombre_visible: nombre que ven las personas; editable. En el alta, si falta, se usa la clave.
 */
class TipoUsuarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        if ($this->isMethod('PUT')) {
            return [
                'nombre_visible' => ['required', 'string', 'max:50'],
                'descripcion' => ['sometimes', 'nullable', 'string', 'max:50'],
            ];
        }

        return [
            'descripcion' => ['required', 'string', 'max:50'],
            'nombre_visible' => ['nullable', 'string', 'max:50'],
        ];
    }

    public function attributes(): array
    {
        return ['descripcion' => 'clave técnica', 'nombre_visible' => 'nombre visible'];
    }
}
