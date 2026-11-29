<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\Evenement;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plan du parcours d'une course, en PDF : information publique, mais seulement pour un
 * événement publié (un brouillon reste invisible). Les admins le voient aussi depuis la fiche.
 */
class ParcoursController extends Controller
{
    public function __invoke(Course $course): Response
    {
        $visible = $course->evenement->statut === Evenement::PUBLIE || auth('admin')->check();
        abort_unless($visible && $course->aUnParcours(), 404);

        return Storage::disk('local')->response($course->parcours_pdf, 'Parcours '.Str::slug($course->nom).'.pdf', [
            'Content-Type' => 'application/pdf',
        ], 'inline');
    }
}
