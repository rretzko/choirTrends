<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Feedback;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens a file attached to feedback, for the Founder. Images are shown in the page; anything else is
 * downloaded, so an uploaded file is never opened as a web page.
 */
class FeedbackAttachmentController extends Controller
{
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx'];

    public function __invoke(Request $request, Feedback $feedback): Response
    {
        abort_unless($request->user()?->isFounder() ?? false, Response::HTTP_FORBIDDEN);
        abort_if($feedback->file_path === null, Response::HTTP_NOT_FOUND);

        $disk = Storage::disk('s3');

        abort_unless($disk->exists($feedback->file_path), Response::HTTP_NOT_FOUND);

        $filename = 'feedback-'.$feedback->id.'.'.strtolower(pathinfo($feedback->file_path, PATHINFO_EXTENSION));
        $inline = self::isImage($feedback->file_path);
        $disposition = ($inline ? 'inline' : 'attachment').'; filename="'.$filename.'"';

        try {
            return redirect($disk->temporaryUrl($feedback->file_path, now()->addMinutes(10), [
                'ResponseContentDisposition' => $disposition,
            ]));
        } catch (RuntimeException) {
            // Drivers without temporary links (local development, tests) stream the file instead
            return $disk->response($feedback->file_path, $filename, [
                'X-Content-Type-Options' => 'nosniff',
            ], $inline ? 'inline' : 'attachment');
        }
    }

    public static function isImage(string $path): bool
    {
        return in_array(Str::lower(pathinfo($path, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true);
    }
}
