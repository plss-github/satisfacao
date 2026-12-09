<?php

namespace GlpiPlugin\Satisfacao;

use CommonDBTM;

/**
 * Resposta de uma pergunta para a pesquisa de satisfação de um chamado.
 */
class Answer extends CommonDBTM
{
    public static $rightname = 'config';

    /** Resposta ausente de pergunta obrigatória. */
    public const ERROR_MANDATORY = 'mandatory';

    /** Valor enviado não é válido para a pergunta (fora da nota, opção inexistente, tamanho...). */
    public const ERROR_INVALID = 'invalid';

    /** Tamanho máximo (em caracteres) de uma resposta de texto ou de comentário "outros". */
    public const MAX_TEXT_LENGTH = 5000;

    public static function getTypeName($nb = 0)
    {
        return _n('Resposta', 'Respostas', $nb, 'satisfacao');
    }

    /**
     * Valida e normaliza a resposta enviada (`$post['answer_<id>']`) para
     * uma pergunta, conforme o tipo e as opções cadastradas. Não grava nada.
     *
     * @param array $question Linha da tabela de perguntas.
     * @param array $post     Dados enviados (normalmente `$_POST`).
     *
     * @return array{value: ?string, error: ?string} `value` é o que deve ser
     *                gravado em `answer` (null = sem resposta); `error` é uma
     *                das constantes ERROR_* ou null quando a resposta é válida.
     */
    public static function normalize(array $question, array $post): array
    {
        $field       = 'answer_' . (int) $question['id'];
        $raw         = $post[$field] ?? null;
        $type        = $question['type'];
        $mandatory   = !empty($question['is_mandatory']);
        $options     = !empty($question['options']) ? (json_decode($question['options'], true) ?: []) : [];
        $options     = array_map('strval', array_values((array) $options));
        $other_label = $question['other_option_label'] ?? null;
        $has_other   = !empty($other_label);

        $fail = static fn(string $error): array => ['value' => null, 'error' => $error];

        $other_text = null;
        if ($has_other && in_array($type, [Question::TYPE_CHECKBOX, Question::TYPE_DROPDOWN], true)) {
            $other_raw = $post[$field . '_other'] ?? '';
            if (!is_string($other_raw)) {
                return $fail(self::ERROR_INVALID);
            }
            $other_raw = trim($other_raw);
            if (mb_strlen($other_raw) > self::MAX_TEXT_LENGTH) {
                return $fail(self::ERROR_INVALID);
            }
            $other_text = $other_raw !== '' ? $other_raw : null;
        }

        switch ($type) {
            case Question::TYPE_CHECKBOX:
                if ($raw === null || $raw === '') {
                    $raw = [];
                }
                if (!is_array($raw)) {
                    return $fail(self::ERROR_INVALID);
                }
                $selected = [];
                foreach ($raw as $item) {
                    if (!is_string($item) || !in_array($item, $options, true)) {
                        return $fail(self::ERROR_INVALID);
                    }
                    $selected[$item] = $item;
                }
                $selected = array_values($selected);
                if ($mandatory && $selected === []) {
                    return $fail(self::ERROR_MANDATORY);
                }
                if ($has_other) {
                    // O comentário só vale se a opção "outros" foi marcada.
                    $other = in_array($other_label, $selected, true) ? $other_text : null;
                    return ['value' => json_encode(['selected' => $selected, 'other' => $other]), 'error' => null];
                }
                return ['value' => json_encode($selected), 'error' => null];

            case Question::TYPE_DROPDOWN:
                if ($raw !== null && !is_string($raw)) {
                    return $fail(self::ERROR_INVALID);
                }
                $choice = trim((string) $raw);
                if ($choice === '') {
                    if ($mandatory) {
                        return $fail(self::ERROR_MANDATORY);
                    }
                } elseif (!in_array($choice, $options, true)) {
                    return $fail(self::ERROR_INVALID);
                }
                if ($has_other) {
                    $other = $choice === $other_label ? $other_text : null;
                    return ['value' => json_encode(['selected' => $choice, 'other' => $other]), 'error' => null];
                }
                return ['value' => $choice !== '' ? $choice : null, 'error' => null];

            case Question::TYPE_RATING:
                if ($raw !== null && !is_string($raw) && !is_int($raw)) {
                    return $fail(self::ERROR_INVALID);
                }
                $note = trim((string) $raw);
                if ($note === '') {
                    return $mandatory ? $fail(self::ERROR_MANDATORY) : ['value' => null, 'error' => null];
                }
                if (!preg_match('/^[1-5]$/', $note)) {
                    return $fail(self::ERROR_INVALID);
                }
                return ['value' => $note, 'error' => null];

            default: // texto livre
                if ($raw !== null && !is_string($raw)) {
                    return $fail(self::ERROR_INVALID);
                }
                $text = trim((string) $raw);
                if ($text === '') {
                    return $mandatory ? $fail(self::ERROR_MANDATORY) : ['value' => null, 'error' => null];
                }
                if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
                    return $fail(self::ERROR_INVALID);
                }
                return ['value' => $text, 'error' => null];
        }
    }
}
