<?php

namespace App\Http\Requests;

class StoreCommercialEvidenceImageRequest extends CommercialRequest
{
    public function rules(): array
    {
        return [
            'uploadToken' => ['required', 'string', 'max:4096'],
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('commercial.images.max_kilobytes'), 'dimensions:max_width=4096,max_height=4096'],
        ];
    }
}
