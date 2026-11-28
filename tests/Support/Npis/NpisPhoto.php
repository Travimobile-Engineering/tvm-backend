<?php

namespace Tests\Support\Npis;

class NpisPhoto
{
    public static function dataUrl(): string
    {
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagejpeg($image, null, 80);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);

        return 'data:image/jpeg;base64,'.base64_encode($jpeg);
    }
}
