<?php

use Illuminate\Http\UploadedFile;
use Webkul\DAM\Helpers\AssetHelper;

/**
 * Builds an upload from raw bytes so the real MIME sniffing decides the type.
 */
function damUploadFromBytes(string $name, string $bytes): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'dam-type-');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, null, null, true);
}

dataset('media samples', function () {
    $pad = str_repeat("\0", 2048);
    $asf = hex2bin('3026B2758E66CF11A6D900AA0062CE6C').$pad;

    return [
        'wma is audio although sniffed as video/x-ms-asf' => ['song.wma', $asf, 'audio'],
        'wmv stays video'                                 => ['clip.wmv', $asf, 'video'],
        'MPEG transport stream .ts is video'              => ['clip.ts', str_repeat("\x47".str_repeat("\0", 187), 20), 'video'],
        'Sun .au audio is audio'                          => ['beep.au', ".snd\0\0\0\x18".$pad, 'audio'],
        'mp4 is video'                                    => ['clip.mp4', pack('N', 24).'ftypmp42'."\0\0\0\0".'mp42isom'.$pad, 'video'],
        'ogg vorbis is audio'                             => ['song.ogg', "OggS\0\x02".str_repeat("\0", 20)."\x01\x1e\x01vorbis".$pad, 'audio'],
        'ogg theora is video despite the .ogg extension'  => ['clip.ogg', "OggS\0\x02".str_repeat("\0", 20)."\x01\x2a\x80theora".$pad, 'video'],
        'pdf is document'                                 => ['file.pdf', "%PDF-1.4\n".$pad, 'document'],
    ];
});

it('classifies media formats by content and extension', function (string $name, string $bytes, string $expected) {
    expect(AssetHelper::getFileType(damUploadFromBytes($name, $bytes)))->toBe($expected);
})->with('media samples');

it('keeps text files as documents even with a media extension', function (string $name) {
    $file = damUploadFromBytes($name, "export const answer: number = 42;\nconsole.log(answer);\n");

    expect(AssetHelper::getFileType($file))->toBe('document');
})->with(['TypeScript source' => 'index.ts', 'text renamed to mp3' => 'notes.mp3']);

it('classifies media extensions without a file', function (string $extension, string $expected) {
    expect(AssetHelper::getFileTypeUsingExtension($extension))->toBe($expected);
})->with([
    'ogg'                           => ['ogg', 'audio'],
    'opus'                          => ['opus', 'audio'],
    'webm'                          => ['webm', 'video'],
    'ts is MPEG-TS or TypeScript'   => ['ts', 'unspecified'],
]);
