<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFamilyRequest;
use App\Http\Requests\UpdateFamilyRequest;
use App\Models\Family;

class FamilyController extends Controller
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
    public function store(StoreFamilyRequest $request): void
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Family $family): void
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Family $family): void
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateFamilyRequest $request, Family $family): void
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Family $family): void
    {
        //
    }
}
