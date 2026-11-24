<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSpeciesRequest;
use App\Http\Requests\UpdateSpeciesRequest;
use App\Models\Species;

class SpeciesController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): void
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): void
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreSpeciesRequest $request): void
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Species $species): void
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Species $species): void
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateSpeciesRequest $request, Species $species): void
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Species $species): void
    {
        //
    }
}
