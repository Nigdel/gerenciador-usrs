<?php

namespace Tests\Unit;

use App\Support\EmpresasGrupo;
use Tests\TestCase;

class EmpresasGrupoTest extends TestCase
{
    public function test_cada_nombre_del_catalogo_resuelve_su_entidad(): void
    {
        $esperado = [
            'FEDERAL RIO VERDE TRANSPORTES E GESTÃO LOG LTDA' => 'federal',
            'FEDERAL SAFETY GESTAO DE RISCOS EM TRANSPORTES LTDA' => 'federal',
            'FEDERAL SOLUÇÕES TÉCNICAS LTDA' => 'federal',
            'KLIOS TRATAMENTO DE DADOS E GESTAO EM TRANSPORTES LTDA' => 'klios',
            'KLIOS TRATAMENTO DE DADOS E SERVIÇOS EM TRANSPORTES LTDA' => 'klios',
            'SUPORTE SOLUÇÕES TÉCNICAS LTDA' => 'klios',
        ];

        foreach ($esperado as $nombre => $entidad) {
            $this->assertSame($entidad, EmpresasGrupo::entidadPorNombre($nombre), "Falta la entidad para {$nombre}.");
        }
    }

    public function test_el_nombre_se_compara_sin_mayusculas_acentos_ni_espacios_extra(): void
    {
        $this->assertSame('klios', EmpresasGrupo::entidadPorNombre('  Klios   Tratamento de Dados e Gestão em Transportes Ltda '));
        $this->assertSame('federal', EmpresasGrupo::entidadPorNombre('federal solucoes tecnicas ltda'));
        $this->assertSame('klios', EmpresasGrupo::entidadPorNombre('Suporte Soluções Técnicas Ltda'));
    }

    public function test_el_prefijo_resuelve_nombres_fuera_del_catalogo(): void
    {
        $this->assertSame('klios', EmpresasGrupo::entidadPorNombre('KLIOS SERVIÇOS LTDA'));
        $this->assertSame('federal', EmpresasGrupo::entidadPorNombre('FEDERAL TRANSPORTES LTDA'));
        $this->assertSame('klios', EmpresasGrupo::entidadPorNombre('SUPORTE TECNICO LTDA'));
    }

    public function test_un_nombre_que_no_es_del_grupo_no_tiene_entidad(): void
    {
        $this->assertNull(EmpresasGrupo::entidadPorNombre('OUTRA EMPRESA LTDA'));
        $this->assertNull(EmpresasGrupo::entidadPorNombre(''));
        $this->assertNull(EmpresasGrupo::entidadPorNombre('   '));
    }

    public function test_el_nombre_por_cnpj_acepta_con_y_sin_puntuacion(): void
    {
        $nombre = 'KLIOS TRATAMENTO DE DADOS E GESTAO EM TRANSPORTES LTDA';

        $this->assertSame($nombre, EmpresasGrupo::nombrePorCnpj('02.608.213/0001-26'));
        $this->assertSame($nombre, EmpresasGrupo::nombrePorCnpj('02608213000126'));
        $this->assertSame($nombre, EmpresasGrupo::nombrePorCnpj('02 608 213 0001 26'));
        $this->assertSame('SUPORTE SOLUÇÕES TÉCNICAS LTDA', EmpresasGrupo::nombrePorCnpj('58.514.326/0001-17'));
    }

    public function test_por_cnpj_devuelve_la_ficha_completa(): void
    {
        $empresa = EmpresasGrupo::porCnpj('12492733000170');

        $this->assertSame('FEDERAL SOLUÇÕES TÉCNICAS LTDA', $empresa['nombre'] ?? null);
        $this->assertSame('12.492.733/0001-70', $empresa['cnpj'] ?? null);
        $this->assertSame('federal', $empresa['entidad'] ?? null);
        $this->assertSame('Ativa', $empresa['estado'] ?? null);
    }

    public function test_un_cnpj_desconocido_no_tiene_nombre(): void
    {
        $this->assertNull(EmpresasGrupo::nombrePorCnpj('00.000.000/0001-00'));
        $this->assertNull(EmpresasGrupo::nombrePorCnpj(''));
        $this->assertNull(EmpresasGrupo::porCnpj('123'));
    }

    public function test_el_catalogo_tiene_las_seis_sociedades(): void
    {
        $this->assertCount(6, EmpresasGrupo::todas());
    }
}
