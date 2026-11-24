<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePlantCultivarRequest;
use App\Http\Requests\UpdatePlantCultivarRequest;
use App\Models\PlantCultivar;

class PlantCultivarController extends Controller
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
    public function store(StorePlantCultivarRequest $request): void
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(PlantCultivar $plantCultivar): void
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(PlantCultivar $plantCultivar): void
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdatePlantCultivarRequest $request, PlantCultivar $plantCultivar): void
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PlantCultivar $plantCultivar): void
    {
        //
    }
}
