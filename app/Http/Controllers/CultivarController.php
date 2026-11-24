<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCultivarRequest;
use App\Http\Requests\UpdateCultivarRequest;
use App\Models\Cultivar;

class CultivarController extends Controller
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
    public function store(StoreCultivarRequest $request): void
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Cultivar $cultivar): void
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Cultivar $cultivar): void
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateCultivarRequest $request, Cultivar $cultivar): void
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Cultivar $cultivar): void
    {
        //
    }
}
