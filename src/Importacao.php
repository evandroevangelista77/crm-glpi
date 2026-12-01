<?php

namespace GlpiPlugin\Crm;

use RuntimeException;

/** Importação de contatos/oportunidades por planilha CSV (com detecção de duplicados) e exportação completa. */
class Importacao
{
    public const COLUNAS = ['nome', 'empresa', 'cnpj', 'email', 'telefone', 'tipo_cliente', 'canal', 'assunto', 'valor', 'observacoes'];

    public static function modelo(): string
    {
        $sep = ';';
        return "\xEF\xBB\xBF" . implode($sep, self::COLUNAS) . "\n"
            . implode($sep, ['Maria Souza', 'Clínica Exemplo', '11.222.333/0001-81', 'maria@exemplo.com.br', '5511999990000', 'privado', 'indicacao', 'Sistema de agendamento', '15000,00', 'Indicada pelo parceiro']) . "\n";
    }

    private static function headKey(string $h): string
    {
        return strtolower(trim(strtr(iconv('UTF-8', 'ASCII//TRANSLIT', $h) ?: $h, [' ' => '_'])));
    }

    /** Lê uma planilha do Excel (.xlsx ou .xls): a primeira linha é o cabeçalho. */
    public static function parseExcel(string $path): array
    {
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
        $grid = $sheet->toArray('', true, true, false);
        $head = array_map(fn ($h) => self::headKey((string) $h), (array) array_shift($grid));
        $rows = [];
        foreach ($grid as $r) {
            if (count(array_filter($r, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $rows[] = array_combine($head, array_map(fn ($v) => is_float($v) ? (string) $v : trim((string) $v), array_pad(array_slice($r, 0, count($head)), count($head), '')));
        }
        return $rows;
    }

    /** Lê a planilha pelo tipo do arquivo: Excel (.xlsx/.xls) ou CSV. */
    public static function parseAny(string $path, string $originalName = ''): array
    {
        $ext = strtolower(pathinfo($originalName ?: $path, PATHINFO_EXTENSION));
        return in_array($ext, ['xlsx', 'xls'], true) ? self::parseExcel($path) : self::parse($path);
    }

    /** Envia uma planilha do Excel (.xlsx) para download. */
    public static function sendXlsx(array $head, array $rows, string $filename): void
    {
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($head, null, 'A1');
        if ($rows) {
            $sheet->fromArray($rows, null, 'A2');
        }
        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(max(1, count($head)));
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');
        foreach (range(1, count($head)) as $i) {
            $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
        }
        $sheet->freezePane('A2');
        if (PHP_SAPI !== 'cli') {
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: no-store');
        }
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
    }

    /** Modelo de importação em Excel. */
    public static function modeloXlsx(): void
    {
        self::sendXlsx(self::COLUNAS, [['Maria Souza', 'Clínica Exemplo', '11.222.333/0001-81', 'maria@exemplo.com.br', '5511999990000', 'privado', 'indicacao', 'Sistema de agendamento', 15000, 'Indicada pelo parceiro']], 'modelo-importacao-crm.xlsx');
    }

    /** Lê o CSV (separador ; ou ,) e devolve as linhas com as chaves do cabeçalho. */
    public static function parse(string $path): array
    {
        $raw = (string) file_get_contents($path);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
        }
        $first = strtok($raw, "\n");
        $sep = substr_count((string) $first, ';') >= substr_count((string) $first, ',') ? ';' : ',';
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $raw);
        rewind($fh);
        $head = fgetcsv($fh, 0, $sep);
        if (!$head) {
            throw new RuntimeException('Planilha vazia.', 422);
        }
        $head = array_map(fn ($h) => strtolower(trim(strtr(iconv('UTF-8', 'ASCII//TRANSLIT', (string) $h), [' ' => '_']))), $head);
        $rows = [];
        while (($r = fgetcsv($fh, 0, $sep)) !== false) {
            if (count(array_filter($r, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $rows[] = array_combine($head, array_pad(array_slice($r, 0, count($head)), count($head), ''));
        }
        fclose($fh);
        return $rows;
    }

    /** Oportunidade já existente com o mesmo CNPJ, e-mail ou telefone (qualquer situação). */
    public static function duplicateOf(array $r): ?array
    {
        global $DB;
        $c = Conversa::getTable();
        $cnpj = Conversa::cnpjDigits((string) ($r['cnpj'] ?? ''));
        $email = mb_strtolower(trim((string) ($r['email'] ?? '')));
        $phone = preg_replace('/\D+/', '', (string) ($r['telefone'] ?? ''));
        $or = [];
        if (strlen($cnpj) === 14) {
            $or['cnpj'] = Conversa::cnpjMask($cnpj);
        }
        if ($email !== '') {
            $or['email'] = $email;
        }
        if (strlen($phone) >= 10) {
            $or['numero_wa'] = $phone;
        }
        if (!$or) {
            return null;
        }
        return $DB->request(['FROM' => $c, 'WHERE' => ['OR' => $or], 'LIMIT' => 1])->current() ?: null;
    }

    /** Importa. $mode: 'ignorar' (pula duplicados) ou 'atualizar' (completa campos vazios do existente). Devolve contagens e erros. */
    public static function run(array $rows, string $mode, int $funilId = 0): array
    {
        $res = ['novos' => 0, 'duplicados' => 0, 'atualizados' => 0, 'erros' => []];
        foreach ($rows as $i => $r) {
            $line = $i + 2;
            try {
                $in = ['name' => $r['nome'] ?? '', 'company' => $r['empresa'] ?? '', 'cnpj' => $r['cnpj'] ?? '', 'email' => $r['email'] ?? '', 'numero_wa' => $r['telefone'] ?? '',
                    'client_type' => in_array($r['tipo_cliente'] ?? '', ['privado', 'publico'], true) ? $r['tipo_cliente'] : 'privado', 'source' => $r['canal'] ?? 'outros',
                    'subject' => $r['assunto'] ?? '', 'value' => $r['valor'] ?? '', 'notes' => $r['observacoes'] ?? '', 'funil' => $funilId];
                $dup = self::duplicateOf($r);
                if ($dup) {
                    $res['duplicados']++;
                    if ($mode === 'atualizar') {
                        $upd = [];
                        foreach (['company' => 'empresa', 'cnpj' => 'cnpj', 'email' => 'email', 'subject' => 'assunto', 'notes' => 'observacoes'] as $col => $key) {
                            if (trim((string) ($dup[$col] ?? '')) === '' && trim((string) ($r[$key] ?? '')) !== '') {
                                $upd[$col] = $r[$key];
                            }
                        }
                        if ($upd) {
                            $c = new Conversa();
                            $c->getFromDB((int) $dup['id']);
                            $c->update(['id' => (int) $dup['id']] + $upd);
                            $res['atualizados']++;
                        }
                    }
                    continue;
                }
                Conversa::createEntry($in, [], [], false);
                $res['novos']++;
            } catch (\Throwable $e) {
                $res['erros'][] = "Linha $line: " . $e->getMessage();
            }
        }
        return $res;
    }

    /** Exporta oportunidades (todas as situações) ou leads em CSV. */
    public static function export(string $what, string $format = 'csv'): void
    {
        global $DB;
        $cli = PHP_SAPI === 'cli';
        $xlsx = $format === 'xlsx';
        $buf = [];
        if (!$cli && !$xlsx) {
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="CRM-' . $what . '-' . date('Y-m-d') . '.csv"');
        }
        $out = fopen($xlsx ? 'php://memory' : 'php://output', 'w+');
        if (!$xlsx) {
            fwrite($out, "\xEF\xBB\xBF");
        }
        if ($what === 'leads') {
            fputcsv($out, ['Evento', 'Data do evento', 'Nome', 'Empresa', 'Cargo', 'E-mail', 'Telefone', 'Interesse', 'Temperatura', 'Situação', 'Captado em'], ';');
            foreach ($DB->request(['FROM' => Lead::getTable(), 'ORDER' => ['id'], 'LIMIT' => 20000]) as $l) {
                fputcsv($out, [$l['event_name'], $l['event_date'], $l['name'], $l['company'], $l['job_title'], $l['email'], $l['phone'], Lead::INTERESTS[$l['interest']] ?? $l['interest'], $l['temperature'], $l['status'], $l['date_creation']], ';');
            }
        } else {
            $c = Conversa::getTable();
            fputcsv($out, ['Código', 'Empresa', 'Contato', 'E-mail', 'Telefone', 'CNPJ', 'Tipo de cliente', 'Canal', 'Funil', 'Etapa', 'Situação', 'Valor (R$)', 'Fechamento previsto', 'Atendente', 'Assunto', 'Motivo da perda', 'Criada em', 'Fechada em'], ';');
            foreach ($DB->request(['FROM' => $c, 'WHERE' => Conversa::scope($c), 'ORDER' => ['id'], 'LIMIT' => 20000]) as $r) {
                fputcsv($out, [Conversa::code((int) $r['id']), $r['company'], Conversa::displayName($r), $r['email'], $r['numero_wa'], $r['cnpj'], Conversa::CLIENT_TYPES[$r['client_type']][0] ?? '', Conversa::sourceLabel($r['source']),
                    Funil::name((int) $r['plugin_crm_funis_id']), Etapa::all()[(int) $r['plugin_crm_etapas_id']]['name'] ?? '', Conversa::STATUSES[(int) $r['status']][0] ?? '', number_format((float) $r['value'], 2, ',', ''),
                    $r['expected_close'], Conversa::attendantName((int) $r['users_id_attendant']), $r['subject'], $r['lost_reason'], $r['date_creation'], $r['date_closed']], ';');
            }
        }
        if ($xlsx) {
            rewind($out);
            $all = [];
            while (($r = fgetcsv($out, 0, ';')) !== false) {
                $all[] = $r;
            }
            $head = array_shift($all) ?: [];
            self::sendXlsx($head, $all, 'CRM-' . $what . '-' . date('Y-m-d') . '.xlsx');
        }
        fclose($out);
    }
}
