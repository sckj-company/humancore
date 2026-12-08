<?php

namespace App\Http\Resources\V1\Chat;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ChatAttachmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $path = (string) ($this->path ?? '');
        $url = (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) ? $path : null;

        return [
            'id' => $this->id,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size' => (int) $this->size,
            'is_image' => (bool) $this->is_image,
            'url' => $url,
            'download_url' => 'chat/attachments/'.$this->id.'/download',
        ];
    }
}
