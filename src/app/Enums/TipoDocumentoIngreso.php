<?php

namespace App\Enums;

use Illuminate\Support\Str;

enum TipoDocumentoIngreso: string
{
    case Aso = 'aso';
    case AtestadoPcd = 'atestado_pcd';
    case Curriculo = 'curriculo';
    case Cpf = 'cpf';
    case CpfFilho = 'cpf_filho';
    case Rg = 'rg';
    case Cnh = 'cnh';
    case CarteiraTrabalho = 'carteira_trabalho';
    case CartaoVacinaFilho = 'cartao_vacina_filho';
    case CartaoVacinacao = 'cartao_vacinacao';
    case CertidaoCasamento = 'certidao_casamento';
    case CertidaoNascimentoFilho = 'certidao_nascimento_filho';
    case Reservista = 'reservista';
    case ComprovanteEndereco = 'comprovante_endereco';
    case DeclaracaoEscolarFilho = 'declaracao_escolar_filho';
    case TituloEleitor = 'titulo_eleitor';
    case ComprovanteEscolaridade = 'comprovante_escolaridade';
    case ExtratoPis = 'extrato_pis';
    case FotoTresPorQuatro = 'foto_3x4';
    case Outro = 'outro';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Aso => 'Atestado de Saúde Ocupacional (ASO)',
            self::AtestadoPcd => 'Atestado para pessoa com deficiência',
            self::Curriculo => 'Currículo',
            self::Cpf => 'CPF',
            self::CpfFilho => 'CPF do filho',
            self::Rg => 'RG',
            self::Cnh => 'Carteira Nacional de Habilitação (CNH)',
            self::CarteiraTrabalho => 'Carteira de Trabalho (CTPS)',
            self::CartaoVacinaFilho => 'Cartão de vacina do filho',
            self::CartaoVacinacao => 'Cartão de vacinação',
            self::CertidaoCasamento => 'Certidão de casamento',
            self::CertidaoNascimentoFilho => 'Certidão de nascimento do filho',
            self::Reservista => 'Certificado de reservista',
            self::ComprovanteEndereco => 'Comprovante de endereço',
            self::DeclaracaoEscolarFilho => 'Declaração escolar do filho',
            self::TituloEleitor => 'Título de eleitor',
            self::ComprovanteEscolaridade => 'Comprovante de escolaridade',
            self::ExtratoPis => 'Extrato do PIS',
            self::FotoTresPorQuatro => 'Foto 3x4',
            self::Outro => 'Outro',
        };
    }

    public function tipoId(): ?int
    {
        return match ($this) {
            self::Aso => 5,
            self::Curriculo => 89,
            self::Cpf => 76,
            self::Rg => 75,
            self::Cnh => 74,
            self::CarteiraTrabalho => 72,
            self::FotoTresPorQuatro => 114,
            self::ComprovanteEndereco => 77,
            self::CertidaoCasamento => 91,
            self::CartaoVacinacao => 291,
            self::CartaoVacinaFilho => 93,
            self::CertidaoNascimentoFilho => 86,
            self::Reservista => 85,
            self::TituloEleitor => 90,
            self::ComprovanteEscolaridade => 81,
            self::ExtratoPis => 87,
            self::AtestadoPcd,
            self::CpfFilho,
            self::DeclaracaoEscolarFilho,
            self::Outro => null,
        };
    }

    public static function fromTipoId(int $tipoId): ?self
    {
        foreach (self::cases() as $tipo) {
            if ($tipo->tipoId() === $tipoId) {
                return $tipo;
            }
        }

        return null;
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
            'curriculo',
            'curriculum' => self::Curriculo,
            'cpf',
            'documento-cpf' => self::Cpf,
            'cpf-filho',
            'cpf-do-filho',
            'cpf-dos-filhos' => self::CpfFilho,
            'rg',
            'documento-de-identidade',
            'registro-geral' => self::Rg,
            'cnh',
            'carteira-nacional-de-habilitacao' => self::Cnh,
            'carteira-trabalho',
            'carteira-de-trabalho',
            'ctps' => self::CarteiraTrabalho,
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
            'titulo-eleitor',
            'titulo-de-eleitor' => self::TituloEleitor,
            'comprovante-escolaridade',
            'comprovante-de-escolaridade' => self::ComprovanteEscolaridade,
            'extrato-pis',
            'cartao-do-pis',
            'pis' => self::ExtratoPis,
            'foto-3x4',
            'foto-3-por-4' => self::FotoTresPorQuatro,
            'outro' => self::Outro,
            default => null,
        };
    }
}
