<?php

namespace App\Support\Legal;

/**
 * Os textos legais do Ensino Superior, com data de vigência própria
 * (`lapis.legal.higher_education_effective_from`, ver PrivacyVersion).
 *
 * ESTÃO VAZIOS DE PROPÓSITO: a redação aguarda aprovação do responsável. Quando for aprovada,
 * entra aqui e só aqui. Enquanto não houver nenhum parágrafo, a data configurada é IGNORADA:
 * publicar uma «versão nova» sem texto novo mudaria datas e voltaria a pedir a leitura de
 * documentos iguais.
 */
class HigherEducationLegalTexts
{
    /**
     * Política de Privacidade: secção «Estudantes do ensino superior», a seguir a «Dados de menores».
     *
     * @return list<string>
     */
    public function privacySection(): array
    {
        return [];
    }

    /**
     * Política de Privacidade: parágrafos em «Durante quanto tempo».
     *
     * @return list<string>
     */
    public function privacyRetention(): array
    {
        return [];
    }

    /**
     * Acordo: parágrafos a seguir às categorias de dados.
     *
     * @return list<string>
     */
    public function processingCategories(): array
    {
        return [];
    }

    /**
     * Acordo: parágrafos em «Apoio ao responsável pelo tratamento».
     *
     * @return list<string>
     */
    public function processingSupport(): array
    {
        return [];
    }

    /**
     * Termos: secção «Ensino superior em fase experimental», a seguir aos planos.
     *
     * @return list<string>
     */
    public function termsSection(): array
    {
        return [];
    }

    final public function available(): bool
    {
        return $this->privacySection() !== [] || $this->privacyRetention() !== []
            || $this->processingCategories() !== [] || $this->processingSupport() !== []
            || $this->termsSection() !== [];
    }
}
