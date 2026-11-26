<?php

namespace App\Http\Controllers;

use App\Actions\Generations\CreateGeneration;
use App\Actions\Generations\InsufficientCredits;
use App\Enums\GenerationStatus;
use App\Http\Presenters\GenerationPresenter;
use App\Http\Requests\GenerationRequest;
use App\Reports\UserSpendSummary;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Generations/Create', [
            'sizes' => GenerationRequest::SIZES,
            'qualities' => GenerationRequest::QUALITIES,
            'maxPromptCharacters' => GenerationRequest::MAX_PROMPT_CHARACTERS,
            'maxReferenceImages' => GenerationRequest::MAX_REFERENCE_IMAGES,
        ]);
    }

    public function store(GenerationRequest $request, CreateGeneration $createGeneration): RedirectResponse
    {
        try {
            $createGeneration->handle($request->user(), $request->validated());
        } catch (InsufficientCredits $e) {
            return back()->withErrors(['credits' => $e->getMessage()])->withInput();
        }

        return to_route('generations.index')->with('success', 'Generation queued.');
    }

    public function index(Request $request, UserSpendSummary $summary): Response
    {
        $filter = $request->validate([
            'status' => ['nullable', Rule::in(['running', 'succeeded', 'failed'])],
        ])['status'] ?? null;

        $generations = $request->user()->generations()
            ->when($filter === 'running', fn ($query) => $query->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing]))
            ->when(in_array($filter, ['succeeded', 'failed'], true), fn ($query) => $query->where('status', $filter))
            ->latest('id')
            ->paginate(12)
            ->withQueryString()
            ->through(fn ($generation) => GenerationPresenter::toArray($generation));

        return Inertia::render('Generations/Index', [
            'generations' => $generations,
            'filter' => $filter,
            'summary' => $summary->forUser($request->user()),
        ]);
    }
}
