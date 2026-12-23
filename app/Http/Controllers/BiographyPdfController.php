<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserBiography;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloads a saved biography as a PDF, keeping its rich text (bold, italics, lists, links).
 */
class BiographyPdfController extends Controller
{
    /**
     * The signed-in director's own biography. Reading only, so it also works while impersonating.
     */
    public function own(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        abort_if($user->isAssistant(), Response::HTTP_FORBIDDEN);

        return $this->download($user);
    }

    /**
     * Any director's saved biography, for the Founder. Unsaved previews are not downloadable.
     */
    public function forFounder(Request $request, User $user): Response
    {
        abort_unless($request->user()?->isFounder(), Response::HTTP_FORBIDDEN);

        return $this->download($user);
    }

    private function download(User $user): Response
    {
        $biography = UserBiography::query()->where('user_id', $user->id)->first();

        abort_if($biography === null, Response::HTTP_NOT_FOUND);

        $pdf = Pdf::loadView('pdf.biography', [
            'user' => $user,
            'biography' => $biography,
        ])->setPaper('letter');

        return $pdf->download(Str::slug($user->name ?: 'director').'-biography.pdf');
    }
}
