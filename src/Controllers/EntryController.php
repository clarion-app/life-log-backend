<?php

namespace ClarionApp\LifeLogBackend\Controllers;

use Illuminate\Http\Request;
use ClarionApp\LifeLogBackend\Models\Entry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use App\Http\Controllers\Controller;

class EntryController extends Controller
{
    /**
     * Display a listing of the user's entries.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index()
    {
        $entries = Entry::where('user_id', Auth::id())->with('contacts')->get();
        return response()->json($entries);
    }

    /**
     * Store a newly created entry in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'entry_date' => 'required|date',
            'location_id' => 'nullable|uuid|exists:life_log_locations,id',
            'contacts' => 'nullable|array',
            'contacts.*' => 'uuid|exists:contacts,id'
        ]);

        $entry = new Entry();
        $entry->user_id = Auth::id();
        $entry->title = $validatedData['title'];
        $entry->content = $validatedData['content'];
        $entry->entry_date = $validatedData['entry_date'];
        $entry->location_id = $validatedData['location_id'] ?? null;
        $entry->save();

        if (array_key_exists('contacts', $validatedData)) {
            $entry->contacts()->sync($validatedData['contacts']);
        }

        return response()->json($entry->load('contacts'), 201);
    }

    /**
     * Display the specified entry.
     *
     * @param  string  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($id)
    {
        $entry = $this->ownedOrNotFound(Entry::where('user_id', Auth::id())->with('contacts'), $id);
        return response()->json($entry);
    }

    /**
     * Update the specified entry in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id)
    {
        $entry = $this->ownedOrNotFound(Entry::where('user_id', Auth::id()), $id);

        $validatedData = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'entry_date' => 'required|date',
            'location_id' => 'nullable|uuid|exists:life_log_locations,id',
            'contacts' => 'nullable|array',
            'contacts.*' => 'uuid|exists:contacts,id'
        ]);

        $entry->title = $validatedData['title'];
        $entry->content = $validatedData['content'];
        $entry->entry_date = $validatedData['entry_date'];
        $entry->location_id = $validatedData['location_id'] ?? null;
        $entry->save();

        if (array_key_exists('contacts', $validatedData)) {
            $entry->contacts()->sync($validatedData['contacts']);
        }

        return response()->json($entry->load('contacts'));
    }

    /**
     * Remove the specified entry from storage.
     *
     * @param  string  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        $entry = $this->ownedOrNotFound(Entry::where('user_id', Auth::id()), $id);
        $entry->delete();

        return response()->json(null, 204);
    }

    /**
     * The caller's own entry with this id, or a 404 whose message names the
     * model and the id, as Laravel 11 answered for a missing model. Laravel
     * 13 answers a bare "Not Found" unless debug is on, so the not-found
     * answer is made here, the same on both lines.
     *
     * @param  string  $id
     */
    private function ownedOrNotFound(Builder $query, $id): Entry
    {
        try {
            return $query->findOrFail($id);
        } catch (ModelNotFoundException $e) {
            throw new NotFoundHttpException($e->getMessage(), $e);
        }
    }
}
