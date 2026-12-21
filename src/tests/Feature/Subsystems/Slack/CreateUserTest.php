<?php

namespace Tests\Feature\Subsystems\Slack;

use App\Models\Subsystem;
use App\Services\Subsystems\SlackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CreateUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_slack_records_a_manual_invitation_when_scim_is_disabled(): void
    {
        $subsystem = Subsystem::create([
            'nombre' => 'Slack',
            'slug' => 'slack',
            'api_url' => 'https://slack.test',
            'api_config' => ['scim_habilitado' => false],
        ]);
        Http::preventStrayRequests();

        $result = app(SlackService::class)->createUser([
            'nombre_completo' => 'Ana Silva',
            'usuario' => 'ana.silva',
            'email_personal' => 'ana@example.test',
            'email_corporativo' => 'ana.silva@klios.com.br',
        ], $subsystem);

        $this->assertTrue($result->success);
        $this->assertSame('ana.silva@klios.com.br', $result->credencialUsuario);
        $this->assertStringContainsString('Convite registrado manualmente', $result->mensaje);
        Http::assertNothingSent();
    }

    public function test_slack_without_corporate_email_fails_even_in_manual_mode(): void
    {
        $subsystem = Subsystem::create([
            'nombre' => 'Slack',
            'slug' => 'slack',
            'api_url' => 'https://slack.test',
            'api_config' => ['scim_habilitado' => false],
        ]);
        Http::preventStrayRequests();

        $result = app(SlackService::class)->createUser([
            'nombre_completo' => 'Ana Silva',
            'usuario' => 'ana.silva',
            'email_personal' => 'ana@example.test',
        ], $subsystem);

        $this->assertFalse($result->success);
        $this->assertSame('E-mail corporativo não definido.', $result->mensaje);
        Http::assertNothingSent();
    }
}
