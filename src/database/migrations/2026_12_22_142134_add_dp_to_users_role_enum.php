<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * El rol `dp` (Departamento Pessoal) solo accede a la parte cartorial y
     * a los termos de cada gestor, además de poder suspenderlo. El enum es
     * el de la migración que creó la columna (`role` en `users`); se amplía
     * con los valores existentes delante para no perder ningún usuario.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['admin', 'operador', 'auditor', 'dp'])->default('operador')->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Ojo: si ya existe algún usuario con rol `dp`, MySQL truncará ese valor
     * al reducir el enum. Antes de revertir hay que reasignar esos usuarios
     * a otro rol.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['admin', 'operador', 'auditor'])->default('operador')->change();
        });
    }
};
