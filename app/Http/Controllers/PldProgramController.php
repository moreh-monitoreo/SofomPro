<?php

namespace App\Http\Controllers;

use App\Models\PldDocument;
use App\Models\PldTraining;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Pld\PldProgram;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Programa de PLD: documentos del programa (con versiones) y capacitación anual del personal. */
class PldProgramController extends Controller
{
    public function index(Request $request, PldProgram $program)
    {
        $year = (int) $request->input('year', now()->year);
        $doc = fn (PldDocument $d) => [
            'id' => $d->id,
            'type' => $d->type,
            'title' => $d->title,
            'version' => $d->version,
            'approved_at' => $d->approved_at->toDateString(),
            'approved_by_body' => $d->approved_by_body,
            'notes' => $d->notes,
            'sha256' => $d->sha256,
            'uploaded_by' => $d->uploader?->name,
        ];

        return Inertia::render('Pld/Program', [
            'status' => collect($program->documentsStatus())->map(fn ($s) => [
                'type' => $s['type'], 'label' => $s['label'], 'status' => $s['status'], 'review_at' => $s['review_at'],
                'current' => $s['current'] ? $doc($s['current']) : null,
            ]),
            'documents' => PldDocument::with('uploader:id,name')->latest('approved_at')->latest('id')->get()->map($doc),
            'trainings' => PldTraining::withCount('users')->with('users:id,name')->latest('held_at')->limit(100)->get()->map(fn (PldTraining $t) => [
                'id' => $t->id,
                'title' => $t->title,
                'held_at' => $t->held_at->toDateString(),
                'hours' => $t->hours,
                'modality' => $t->modality,
                'instructor' => $t->instructor,
                'topics' => $t->topics,
                'has_evidence' => (bool) $t->evidence_path,
                'attendees' => $t->users->map(fn ($u) => ['name' => $u->name, 'score' => $u->pivot->score, 'passed' => (bool) $u->pivot->passed])->values(),
            ]),
            'year' => $year,
            'untrained' => $program->staffWithoutTraining($year)->map->only('id', 'name', 'email')->values(),
            'staff' => User::whereHas('roles', fn ($q) => $q->whereIn('name', User::STAFF_ROLES))->whereNull('deactivated_at')->orderBy('name')->get(['id', 'name']),
            'types' => PldDocument::TYPES,
            'modalities' => PldTraining::MODALITIES,
        ]);
    }

    public function storeDocument(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(PldDocument::TYPES))],
            'title' => 'required|string|max:255',
            'version' => 'required|string|max:30',
            'approved_at' => 'required|date|before_or_equal:today',
            'approved_by_body' => 'required|string|max:120',
            'notes' => 'nullable|string|max:1000',
            'file' => 'required|file|mimes:pdf,doc,docx|max:20480',
        ], [
            'title.required' => 'Escribe el título del documento.',
            'version.required' => 'Indica la versión.',
            'approved_at.required' => 'Indica la fecha de aprobación.',
            'approved_by_body.required' => 'Indica quién lo aprobó (consejo, comité, auditor…).',
            'file.required' => 'Adjunta el documento.',
            'file.mimes' => 'El documento debe ser PDF o Word.',
        ]);

        if (PldDocument::where('type', $data['type'])->where('version', $data['version'])->exists()) {
            return back()->withErrors(['version' => 'Ya existe esa versión de este documento: usa un número de versión nuevo.']);
        }

        $file = $request->file('file');
        $path = Storage::disk(config('filesystems.documents'))
            ->putFileAs("pld/program/{$data['type']}", $file, $data['type'].'-v'.preg_replace('/[^A-Za-z0-9.\-]/', '_', $data['version']).'-'.now()->format('YmdHis').'.'.$file->extension());

        $document = PldDocument::create($data + [
            'path' => $path,
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'uploaded_by' => $request->user()->id,
        ]);
        AuditLogger::record('pld.program_document', $document, null, after: $document->only('type', 'title', 'version', 'approved_at', 'approved_by_body', 'sha256'));

        return back()->with('success', 'Documento guardado. Las versiones anteriores se conservan.');
    }

    public function downloadDocument(PldDocument $document)
    {
        AuditLogger::record('document.viewed', $document, null, note: "Programa de PLD: {$document->title} v{$document->version}");

        return Storage::disk(config('filesystems.documents'))->download($document->path);
    }

    public function storeTraining(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'held_at' => 'required|date|before_or_equal:today',
            'hours' => 'required|numeric|min:0.5|max:200',
            'modality' => ['required', Rule::in(array_keys(PldTraining::MODALITIES))],
            'instructor' => 'nullable|string|max:255',
            'topics' => 'nullable|string|max:5000',
            'attendees' => 'required|array|min:1',
            'attendees.*.user_id' => 'required|integer|distinct|exists:users,id',
            'attendees.*.score' => 'nullable|numeric|min:0|max:100',
            'attendees.*.passed' => 'required|boolean',
            'evidence' => 'nullable|file|mimes:pdf,jpg,jpeg,png,zip|max:20480',
        ], [
            'title.required' => 'Escribe el nombre del curso.',
            'held_at.required' => 'Indica la fecha del curso.',
            'hours.required' => 'Indica la duración en horas.',
            'attendees.required' => 'Marca al personal que tomó el curso.',
        ]);

        $training = DB::transaction(function () use ($data, $request) {
            $training = PldTraining::create(collect($data)->except('attendees', 'evidence')->all() + ['created_by' => $request->user()->id]);
            $training->users()->attach(collect($data['attendees'])->mapWithKeys(fn ($a) => [
                $a['user_id'] => ['score' => $a['score'] ?? null, 'passed' => (bool) $a['passed']],
            ])->all());

            return $training;
        });

        if ($file = $request->file('evidence')) {
            $training->update(['evidence_path' => Storage::disk(config('filesystems.documents'))
                ->putFileAs("pld/trainings/{$training->id}", $file, 'evidencia-'.now()->format('YmdHis').'.'.$file->extension())]);
        }
        AuditLogger::record('pld.training_recorded', $training, null, after: [
            'title' => $training->title, 'held_at' => $data['held_at'], 'hours' => $training->hours, 'attendees' => count($data['attendees']),
        ]);

        return back()->with('success', 'Capacitación registrada.');
    }

    public function downloadEvidence(PldTraining $training)
    {
        abort_unless($training->evidence_path, 404);
        AuditLogger::record('document.viewed', $training, null, note: "Evidencia de capacitación PLD: {$training->title}");

        return Storage::disk(config('filesystems.documents'))->download($training->evidence_path);
    }
}
