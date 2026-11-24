<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePlantRequest;
use App\Http\Requests\UpdatePlantRequest;
use App\Models\Plant;
use Inertia\Inertia;
use Inertia\Response;

class PlantController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): Response
    {
        $plants = Plant::all();

        return Inertia::render('plants/Index', ['plants' => $plants]);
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
    public function store(StorePlantRequest $request): void
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Plant $plant): void
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Plant $plant): void
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdatePlantRequest $request, Plant $plant): void
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Plant $plant): void
    {
        //
    }
}
