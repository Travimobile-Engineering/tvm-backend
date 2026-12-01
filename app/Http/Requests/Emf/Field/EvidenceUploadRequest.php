<?php

namespace App\Http\Requests\Emf\Field;

use App\Http\Requests\Emf\EmfRequest;

class EvidenceUploadRequest extends EmfRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,heic,pdf,doc,docx,txt,mp3,m4a,aac,ogg,wav,webm'],
            'type' => ['sometimes', 'in:photo,id_image,document,audio,voice_note'],
            'reportId' => ['sometimes', 'string', 'max:64'],
        ];
    }
}
