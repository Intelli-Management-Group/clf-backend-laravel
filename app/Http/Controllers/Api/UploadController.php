<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\UploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pion\Laravel\ChunkUpload\Handler\HandlerFactory;
use Pion\Laravel\ChunkUpload\Receiver\FileReceiver;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class UploadController extends Controller
{
    // Max accepted size of a single chunk. 
    private const MAX_CHUNK_KB = 2 * 1024;

    // Max number of chunks per file. Caps at ~225 MB
    private const MAX_CHUNKS = 150;

    private const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    public function __construct(private UploadService $uploads)
    {
    }

    // Receive a single chunk of an upload. Returns progress until final chunk arrives, at which
    // point the chunks are reassembled and the public path is returned.
    public function chunk(Request $request): JsonResponse
    {
        $request->validate([
            'flowIdentifier'  => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9_-]+$/'],
            'flowChunkNumber' => ['required', 'integer', 'min:1'],
            'flowTotalChunks' => ['required', 'integer', 'min:1', 'max:' . self::MAX_CHUNKS],
            'flowFilename'    => ['required', 'string', 'max:255'],
            'file'            => ['required', 'array', 'size:1'],
            'file.0'          => ['required', 'file', 'max:' . self::MAX_CHUNK_KB],
        ]);

        $receiver = new FileReceiver(
            $request->file('file')[0],
            $request,
            HandlerFactory::classFromRequest($request)
        );

        $save = $receiver->receive();

        if (! $save->isFinished()) {
            return response()->json(['done' => $save->handler()->getPercentageDone()]);
        }

        return $this->storeAssembled($save->getFile()->getPathname(), $request->input('flowFilename'));
    }

    // Reassemble the chunks into a single file
    private function storeAssembled(string $assembled, string $filename): JsonResponse
    {
        $mime = mime_content_type($assembled);

        if (! in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            @unlink($assembled);
            return response()->json(['message' => 'The file must be an image.'], 422);
        }

        $file = new UploadedFile($assembled, $filename, $mime, null, true);
        $path = $this->uploads->store($file, UploadService::PENDING_FOLDER);

        return response()->json(['path' => $path]);
    }
}
