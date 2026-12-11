<?php

namespace App\Enums;

use Illuminate\Support\Str;

enum TipoDocumentoIngreso: string
{
    case Aso = 'aso';
    case AtestadoPcd = 'atestado_pcd';
    case CpfFilho = 'cpf_filho';
    case CartaoVacinaFilho = 'cartao_vacina_filho';
    case CartaoVacinacao = 'cartao_vacinacao';
    case CertidaoCasamento = 'certidao_casamento';
    case CertidaoNascimentoFilho = 'certidao_nascimento_filho';
    case Reservista = 'reservista';
    case ComprovanteEndereco = 'comprovante_endereco';
    case DeclaracaoEscolarFilho = 'declaracao_escolar_filho';
    case FotoTresPorQuatro = 'foto_3x4';
    case Outro = 'outro';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Aso => 'Atestado de Saúde Ocupacional (ASO)',
            self::AtestadoPcd => 'Atestado para pessoa com deficiência',
            self::CpfFilho => 'CPF do filho',
            self::CartaoVacinaFilho => 'Cartão de vacina do filho',
            self::CartaoVacinacao => 'Cartão de vacinação',
            self::CertidaoCasamento => 'Certidão de casamento',
            self::CertidaoNascimentoFilho => 'Certidão de nascimento do filho',
            self::Reservista => 'Certificado de reservista',
            self::ComprovanteEndereco => 'Comprovante de endereço',
            self::DeclaracaoEscolarFilho => 'Declaração escolar do filho',
            self::FotoTresPorQuatro => 'Foto 3x4',
            self::Outro => 'Outro',
        };
    }

    public function obrigatorio(): bool
    {
        return in_array($this, [
            self::Aso,
            self::CartaoVacinacao,
            self::ComprovanteEndereco,
            self::FotoTresPorQuatro,
        ], true);
    }

    public static function fromSlug(string $slug): ?self
    {
        return match (Str::slug($slug)) {
            'aso',
            'aso-atestado-de-saude-ocupacional',
            'atestado-de-saude-ocupacional',
            'exame-aso',
            'exame-aso-admissional' => self::Aso,
            'atestado-pcd',
            'atestado-medico-pcd',
            'atestado-pessoa-com-deficiencia' => self::AtestadoPcd,
            'cpf-filho',
            'cpf-do-filho',
            'cpf-dos-filhos' => self::CpfFilho,
            'cartao-vacina-filho',
            'cartao-de-vacina-do-filho',
            'cartao-vacinacao-filho' => self::CartaoVacinaFilho,
            'cartao-vacinacao',
            'cartao-de-vacinacao',
            'carteira-vacinacao',
            'carteira-de-vacinacao' => self::CartaoVacinacao,
            'certidao-casamento',
            'certidao-de-casamento' => self::CertidaoCasamento,
            'certidao-nascimento-filho',
            'certidao-de-nascimento-do-filho' => self::CertidaoNascimentoFilho,
            'reservista',
            'certificado-de-reservista' => self::Reservista,
            'comprovante-de-endereco',
            'comprovante-de-residencia',
            'comprovante-endereco',
            'comprovante-residencia' => self::ComprovanteEndereco,
            'declaracao-escolar-filho',
            'declaracao-escolar-do-filho' => self::DeclaracaoEscolarFilho,
            'foto-3x4',
            'foto-3-por-4' => self::FotoTresPorQuatro,
            'outro' => self::Outro,
            default => null,
        };
    }
}
