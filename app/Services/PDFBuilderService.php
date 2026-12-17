<?php

namespace App\Services;

use App\Models\BudgetAllocation;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;
use Throwable;

/**
 * Responsável por gerar os PDFs do processo de pagamento do TFD.
 *
 * - Memorando de pagamento (pdf/payment-memo.blade.php).
 * - PDF mesclado do processo: capa da ajuda de custo, anexos, parecer médico,
 *   ordem de passagem e documentos dos passageiros, nessa ordem.
 *
 * Cada template recebe os dados já formatados em uma única variável; o template só exibe.
 * Município/UF são resolvidos pelos códigos IBGE (city_ibge_code / state_code): a lista de
 * municípios (~5.570) é baixada uma vez da API de localidades do IBGE e fica em cache;
 * se a API estiver fora do ar, usa os textos de fallback e o PDF é gerado mesmo assim.
 */
class PDFBuilderService
{
    /*
    |--------------------------------------------------------------------------
    | Configuração Geral
    |--------------------------------------------------------------------------
    */

    private const FALLBACK = 'NÃO INFORMADO';
    private const ISSUE_CITY = 'Cuiabá';

    /** Caminhos relativos a public/; usa o primeiro que existir. */
    private const LOGO_SES_PATHS = ['assets/images/logo_ses.png', 'assets/image/logo_ses.png'];
    private const LOGO_SUS_PATHS = ['assets/image/logo_sus.png', 'assets/images/logo_sus.png'];

    private const MONTHS = [
        1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril',
        5 => 'maio', 6 => 'junho', 7 => 'julho', 8 => 'agosto',
        9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro',
    ];

    /** Siglas usadas nas diárias (daily_cost.type) e o texto por extenso. */
    private const BENEFICIARY_TYPES = [
        'PAC' => 'PACIENTE',
        'PCT' => 'PACIENTE',
        'AC'  => 'ACOMPANHANTE',
        'DOA' => 'DOADOR',
    ];

    /** Enum Specialty do frontend: a chave gravada no banco → o texto exibido. */
    private const SPECIALTIES = [
        'ACUPUNTURA' => 'Acupuntura',
        'ALERGIA_E_IMUNOLOGIA' => 'Alergia e imunologia',
        'ANESTESIOLOGIA' => 'Anestesiologia',
        'ANGIOLOGIA' => 'Angiologia',
        'CARDIOLOGIA' => 'Cardiologia',
        'CIRURGIA_CARDIOVASCULAR' => 'Cirurgia cardiovascular',
        'CIRURGIA_DA_MAO' => 'Cirurgia da mão',
        'CIRURGIA_DE_CABECA_E_PESCOCO' => 'Cirurgia de cabeça e pescoço',
        'CIRURGIA_DO_APARELHO_DIGESTIVO' => 'Cirurgia do aparelho digestivo',
        'CIRURGIA_GERAL' => 'Cirurgia geral',
        'CIRURGIA_ONCOLOGICA' => 'Cirurgia oncológica',
        'CIRURGIA_PEDIATRICA' => 'Cirurgia pediátrica',
        'CIRURGIA_PLASTICA' => 'Cirurgia plástica',
        'CIRURGIA_TORACICA' => 'Cirurgia torácica',
        'CIRURGIA_VASCULAR' => 'Cirurgia vascular',
        'CLINICA_MEDICA' => 'Clínica médica',
        'COLOPROCTOLOGIA' => 'Coloproctologia',
        'DERMATOLOGIA' => 'Dermatologia',
        'ENDOCRINOLOGIA_E_METABOLOGIA' => 'Endocrinologia e metabologia',
        'ENDOSCOPIA' => 'Endoscopia',
        'GASTROENTEROLOGIA' => 'Gastroenterologia',
        'GENETICA_MEDICA' => 'Genética médica',
        'GERIATRIA' => 'Geriatria',
        'GINECOLOGIA_E_OBSTETRICIA' => 'Ginecologia e obstetrícia',
        'HEMATOLOGIA_E_HEMOTERAPIA' => 'Hematologia e hemoterapia',
        'HOMEOPATIA' => 'Homeopatia',
        'INFECTOLOGIA' => 'Infectologia',
        'MASTOLOGIA' => 'Mastologia',
        'MEDICINA_DE_EMERGENCIA' => 'Medicina de emergência',
        'MEDICINA_DE_FAMILIA_E_COMUNIDADE' => 'Medicina de família e comunidade',
        'MEDICINA_DO_TRABALHO' => 'Medicina do trabalho',
        'MEDICINA_DO_TRAFEGO' => 'Medicina do tráfego',
        'MEDICINA_ESPORTIVA' => 'Medicina esportiva',
        'MEDICINA_FISICA_E_REABILITACAO' => 'Medicina física e reabilitação',
        'MEDICINA_INTENSIVA' => 'Medicina intensiva',
        'MEDICINA_LEGAL_E_PERICIA_MEDICA' => 'Medicina legal e perícia médica',
        'MEDICINA_NUCLEAR' => 'Medicina nuclear',
        'MEDICINA_PREVENTIVA_E_SOCIAL' => 'Medicina preventiva e social',
        'NEFROLOGIA' => 'Nefrologia',
        'NEUROCIRURGIA' => 'Neurocirurgia',
        'NEUROLOGIA' => 'Neurologia',
        'NUTROLOGIA' => 'Nutrologia',
        'OFTALMOLOGIA' => 'Oftalmologia',
        'ONCOLOGIA_CLINICA' => 'Oncologia clínica',
        'ORTOPEDIA_E_TRAUMATOLOGIA' => 'Ortopedia e traumatologia',
        'OTORRINOLARINGOLOGIA' => 'Otorrinolaringologia',
        'PATOLOGIA' => 'Patologia',
        'PATOLOGIA_CLINICA_MEDICINA_LABORATORIAL' => 'Patologia clínica/medicina laboratorial',
        'PEDIATRIA' => 'Pediatria',
        'PNEUMOLOGIA' => 'Pneumologia',
        'PSIQUIATRIA' => 'Psiquiatria',
        'RADIOLOGIA_E_DIAGNOSTICO_POR_IMAGEM' => 'Radiologia e diagnóstico por imagem',
        'RADIOTERAPIA' => 'Radioterapia',
        'REUMATOLOGIA' => 'Reumatologia',
        'UROLOGIA' => 'Urologia',
    ];

    /** Tipos de passageiro aéreo (travel_passengers.type). */
    private const PASSENGER_TYPES = [
        'ADT' => 'ADULTO',
        'CHD' => 'CRIANÇA',
        'INF' => 'BEBÊ',
    ];

    /*
    |--------------------------------------------------------------------------
    | Memorando de Pagamento
    |--------------------------------------------------------------------------
    */

    private const DOCUMENT_SUFFIX = 'AJUDA DE CUSTO/COTFD/GBSAREG/SES/SUS-MT';

    /** Dotação usada se não houver registro em budget_allocations. */
    private const DEFAULT_BUDGET = [
        'program'               => '0526',
        'active_project'        => '2545',
        'nature_of_expenditure' => '3.3.90.00.00',
        'source'                => '2.600.0000',
    ];

    /*
    |--------------------------------------------------------------------------
    | Localidades IBGE
    |--------------------------------------------------------------------------
    */

    private const MUNICIPALITIES_URL = 'https://servicodados.ibge.gov.br/api/v1/localidades/municipios';
    private const CACHE_KEY = 'ibge.municipios.nivelado';
    private const CACHE_TTL_DAYS = 30;
    private const HTTP_TIMEOUT_SECONDS = 15;

    /** @var array<int, array{nome: string, uf_id: int, uf_sigla: string, uf_nome: string}>|null */
    private ?array $municipalities = null;

    /** @var array<string, string|null> Logos já convertidas em base64 nesta requisição. */
    private array $logoCache = [];

    // =========================================================================
    // API PÚBLICA
    // =========================================================================

    /**
     * Relacionamentos necessários para montar o memorando de pagamento.
     */
    public function paymentMemoRelations(): array
    {
        return [
            'patientRequest.report.patientCare.patient',
            'patientRequest.report.cid',
            'patientRequest.hospitalUnity',
            'patientRequest.medicalProfessional',
            'costAssistance.costAssistanceDailies.dailyCost',
            'travel.passengers.escort',
        ];
    }

    /**
     * Relacionamentos necessários para o PDF mesclado do processo.
     */
    public function mergedPdfRelations(): array
    {
        return [
            'paymentAttachments.patientRequestAttachment.archive',
            'patientRequest.report.patientCare.patient',
            'patientRequest.report.cid',
            'patientRequest.travels.passengers.patient',
            'patientRequest.travels.passengers.escort',
            'patientRequest.hospitalUnity',
            'patientRequest.medicalProfessional',
            'patientRequest.travelProfessional',
            'costAssistance.passenger.patient',
            'costAssistance.passenger.escort',
            'costAssistance.costAssistanceDailies.dailyCost',
            'travel.passengers.patient.fileDocument',
            'travel.passengers.escort.fileDocument',
            'travel.routes',
        ];
    }

    /**
     * PDF do memorando de pagamento (binário).
     */
    public function buildPaymentMemoPdf(Payment $payment): string
    {
        return $this->renderView('pdf.payment-memo', ['memo' => $this->buildPaymentMemo($payment)]);
    }

    /**
     * Dados já formatados para o template pdf/payment-memo.blade.php.
     */
    public function buildPaymentMemo(Payment $payment): array
    {
        $payment->loadMissing($this->existingRelations($payment, $this->paymentMemoRelations()));
        $data = $payment->toArray();

        $dailies = data_get($data, 'cost_assistance.cost_assistance_dailies') ?? [];
        $rows = $this->dailyRows($dailies);
        $totalDays = array_sum(array_column($rows, 'amount'));
        $totalValue = $this->totalValue($data, $rows);
        $now = Carbon::now();

        return [
            'logo_ses'            => $this->logo(self::LOGO_SES_PATHS),
            'logo_sus'            => $this->logo(self::LOGO_SUS_PATHS),
            'document_label'      => $this->documentLabel($data['document_number'] ?? null, $payment->id, $now),
            'issue_date'          => $this->issueDate($now),
            'sigadoc'             => $this->text($data['sigadoc'] ?? null),
            'creditor'            => $this->text($data['creditor'] ?? null),
            'patient_name'        => $this->upper(data_get($data, 'patient_request.report.patient_care.patient.name')),
            'cid_code'            => $this->text(data_get($data, 'patient_request.report.cid.code')),
            'escort_names'        => $this->escortNames(data_get($data, 'travel.passengers') ?? []),
            'hospital_name'       => $this->upper(data_get($data, 'patient_request.hospital_unity.name')),
            'hospital_location'   => mb_strtoupper($this->hospitalLocation($data, '/')),
            'doctor_name'         => $this->upper(data_get($data, 'patient_request.medical_professional.name')),
            'consultation_period' => $this->consultationPeriod($data['travel'] ?? [], $dailies),
            'rows'                => $rows,
            'total_days'          => $totalDays,
            'total_value'         => $this->money($totalValue),
            'budget'              => $this->budget(),
            'pta_year'            => $now->year,
        ];
    }

    /**
     * PDF mesclado completo do processo (binário), nesta ordem:
     *
     * 1. Solicitação de ajuda de custo (gerada)
     * 2. Requerimento de ajuda de custo (anexo 1)
     * 3. Declaração médica (anexo 2, só quando há 4 anexos)
     * 4. Parecer médico (gerado)
     * 5. Ordem de passagem (gerada)
     * 6. Documentos dos passageiros (paciente e acompanhantes)
     * 7. Comprovante bancário (anexo 3 com 4 anexos; senão anexo 2)
     * 8. Situação cadastral (anexo 4 com 4 anexos; senão anexo 3)
     */
    public function buildMergedPdf(Payment $payment): string
    {
        $payment->loadMissing($this->existingRelations($payment, $this->mergedPdfRelations()));

        $data = $payment->toArray();
        $attachments = $this->paymentAttachments($payment);
        $hasMedicalStatement = count($attachments) === 4;

        $fpdi = new Fpdi();

        // 1. Solicitação de ajuda de custo
        $this->appendPdfFromStream(
            $fpdi,
            $this->renderView('pdf.cost-assistance', ['doc' => $this->buildCostAssistance($data)])
        );

        // 2. Requerimento de ajuda de custo
        $this->appendAttachmentAt($fpdi, $attachments, 0);

        // 3. Declaração médica
        if ($hasMedicalStatement) {
            $this->appendAttachmentAt($fpdi, $attachments, 1);
        }

        // 4. Parecer médico
        $this->appendPdfFromStream(
            $fpdi,
            $this->renderView('pdf.medical-opinion', [
                'doc' => $this->buildMedicalOpinion($data, $this->medicalOpinionContent($payment)),
            ])
        );

        // 5. Ordem de passagem
        $this->appendPdfFromStream(
            $fpdi,
            $this->renderView('pdf.travel', ['doc' => $this->buildTravel($data)])
        );

        // 6. Documentos dos passageiros
        foreach (data_get($data, 'travel.passengers') ?? [] as $passenger) {
            foreach (['patient', 'escort'] as $person) {
                $document = data_get($passenger, "{$person}.file_document");
                if (is_array($document) && $document !== []) {
                    $this->appendAttachment($fpdi, $document);
                }
            }
        }

        // 7. Comprovante bancário
        $this->appendAttachmentAt($fpdi, $attachments, $hasMedicalStatement ? 2 : 1);

        // 8. Situação cadastral
        $this->appendAttachmentAt($fpdi, $attachments, $hasMedicalStatement ? 3 : 2);

        return $fpdi->Output('S');
    }

    // =========================================================================
    // DOCUMENTO: SOLICITAÇÃO DE AJUDA DE CUSTO
    // =========================================================================

    private function buildCostAssistance(array $data): array
    {
        $patient = data_get($data, 'patient_request.report.patient_care.patient') ?? [];
        $costAssistance = $data['cost_assistance'] ?? [];
        $dailies = $costAssistance['cost_assistance_dailies'] ?? [];
        $rows = $this->dailyRows($dailies);
        $totalValue = $this->money($this->totalValue($data, $rows));
        $beneficiary = data_get($costAssistance, 'passenger.patient')
            ?? data_get($costAssistance, 'passenger.escort')
            ?? [];
        $hasBankAccount = trim((string) ($costAssistance['account'] ?? '')) !== '';
        [$start, $end] = $this->consultationRange($data['travel'] ?? [], $dailies);

        return [
            'logo_ses'          => $this->logo(self::LOGO_SES_PATHS),
            'patient_name'      => $this->upper($patient['name'] ?? null),
            'patient_document'  => $this->documentLabelFor($patient),
            'patient_address'   => $this->addressLine($patient),
            'patient_phone'     => $this->phone($patient['phone'] ?? null),
            'patient_cellphone' => $this->phone($patient['cell_phone'] ?? null),
            'escort_names'      => $this->allEscortNames($data),
            'specialty'         => $this->specialty(data_get($data, 'patient_request.report.specialty')),
            'diagnosis'         => $this->cidLabel($data),
            'hospital_name'     => $this->upper(data_get($data, 'patient_request.hospital_unity.name')),
            'hospital_location' => $this->hospitalLocation($data, ' - ', titleCase: true),
            'consultation_date' => $this->formatDate(data_get($data, 'patient_request.consultation_date')),
            'doctor_name'       => $this->upper(data_get($data, 'patient_request.medical_professional.name')),
            'request_date'      => $this->formatDate($costAssistance['created_at'] ?? null) ?? Carbon::now()->format('d/m/Y'),
            'sigadoc'           => $this->text($data['sigadoc'] ?? null),
            'bank_transfer'     => $hasBankAccount,
            'beneficiary_name'  => $this->upper($beneficiary['name'] ?? null),
            'beneficiary_doc'   => $this->documentLabelFor($beneficiary),
            'bank'              => $this->upper($costAssistance['bank'] ?? null),
            'agency'            => $this->text($costAssistance['agency'] ?? null),
            'account'           => $this->text($costAssistance['account'] ?? null),
            'total_value'       => $totalValue,
            'observation'       => $this->costAssistanceObservation($dailies, $start, $end, $totalValue),
            'generated_at'      => Carbon::now()->format('d/m/Y') . ' às ' . Carbon::now()->format('H:i:s'),
        ];
    }

    /**
     * Ex.: "SOLICITAÇÃO DE AJUDA DE CUSTO REFERENTE AS DATAS DE 15/10/2026 À 16/10/2026.
     * SOLICITA-SE 1 D C/ PERNOITE PARA PACIENTE, 1 D S/ PERNOITE PARA PACIENTE.
     * TOTALIZANDO O VALOR DE R$ 600,00."
     */
    private function costAssistanceObservation(array $dailies, ?Carbon $start, ?Carbon $end, string $totalValue): string
    {
        $parts = [];

        if ($start && $end) {
            $parts[] = sprintf(
                'SOLICITAÇÃO DE AJUDA DE CUSTO REFERENTE AS DATAS DE %s À %s.',
                $start->format('d/m/Y'),
                $end->format('d/m/Y')
            );
        }

        $items = [];
        foreach ($dailies as $daily) {
            $amount = (int) ($daily['amount'] ?? 0);
            $name = mb_strtoupper($this->text(data_get($daily, 'daily_cost.name', 'DIÁRIA')));
            $type = $this->beneficiaryLabel($this->dailyType($daily));

            $items[] = trim("{$amount} {$name}" . ($type ? " PARA {$type}" : ''));
        }

        if ($items !== []) {
            $parts[] = 'SOLICITA-SE ' . implode(', ', $items) . '.';
        }

        $parts[] = "TOTALIZANDO O VALOR DE {$totalValue}.";

        return implode(' ', $parts);
    }

    // =========================================================================
    // DOCUMENTO: PARECER MÉDICO
    // =========================================================================

    private function buildMedicalOpinion(array $data, string $content): array
    {

        return [
            'logo_ses'          => $this->logo(self::LOGO_SES_PATHS),
            'patient_name'      => $this->upper(data_get($data, 'patient_request.report.patient_care.patient.name')),
            'diagnosis'         => $this->cidLabel($data),
            'hospital_name'     => $this->upper(data_get($data, 'patient_request.hospital_unity.name')),
            'hospital_location' => $this->hospitalLocation($data, ' - ', titleCase: true),
            'consultation_date' => $this->formatDate(data_get($data, 'patient_request.consultation_date')) ?? self::FALLBACK,
            'sigadoc'           => $this->text($data['sigadoc'] ?? null),
            // Conteúdo vem do editor de texto do parecer (HTML).
            'opinion_html'      => $content !== '' ? $content : '<p>Nenhum parecer informado.</p>',
            'doctor_name'       => $this->upper(data_get($data, 'patient_request.medical_professional.name')),
            'issue_date'        => $this->issueDate(Carbon::now()),
        ];
    }

    /**
     * Parecer aprovado do MÉDICO da solicitação (mesma regra do medical_status do model:
     * opinião aprovada do medical_professional_id). Não usa o append medical_approved_opinion
     * porque ele não filtra o profissional e pode trazer o parecer social.
     */
    private function medicalOpinionContent(Payment $payment): string
    {
        $patientRequest = $payment->patientRequest;
        if (! $patientRequest) {
            return '';
        }

        $opinion = $patientRequest->opinions()
            ->where('is_approved', true)
            ->where('professional_id', $patientRequest->medical_professional_id)
            ->latest('id')
            ->first();

        return trim((string) ($opinion?->content ?? ''));
    }

    // =========================================================================
    // DOCUMENTO: ORDEM DE PASSAGEM
    // =========================================================================

    private function buildTravel(array $data): array
    {
        $travel = $data['travel'] ?? [];
        $passengers = [];
        $fares = [];
        $discounts = [];
        $totals = ['tariff' => 0.0, 'tax' => 0.0, 'total' => 0.0];

        foreach ($travel['passengers'] ?? [] as $passenger) {
            // Passageiro com escort_id é acompanhante; sem ele, é o paciente.
            $person = ! empty($passenger['escort_id'])
                ? ($passenger['escort'] ?? [])
                : ($passenger['patient'] ?? []);
            [$firstName, $lastName] = $this->splitName($person['name'] ?? '');

            $tariff = (float) ($passenger['tariff'] ?? 0);
            $tax = (float) ($passenger['tax'] ?? 0);
            $discount = (float) ($passenger['discount'] ?? 0);
            // Mesma regra da tela de passageiros: (tarifa + taxa) - desconto%.
            $total = ($tariff + $tax) * (1 - $discount / 100);

            $passengers[] = [
                'first_name' => $firstName,
                'last_name'  => $lastName,
                'type'       => $this->text($passenger['type'] ?? null),
                'gender'     => $this->genderInitial($person['sex'] ?? $person['gender'] ?? null),
                'seat'       => trim((string) ($passenger['seat'] ?? '')),
            ];

            $fares[] = [
                'type'   => self::PASSENGER_TYPES[mb_strtoupper((string) ($passenger['type'] ?? ''))]
                    ?? $this->text($passenger['type'] ?? null),
                'tariff' => $this->money($tariff),
                'tax'    => $this->money($tax),
                'total'  => $this->money($total),
            ];

            if ($discount > 0) {
                $discounts[] = '% ' . number_format($discount, 2, ',', '.');
            }

            $totals['tariff'] += $tariff;
            $totals['tax'] += $tax;
            $totals['total'] += $total;
        }

        $routes = array_map(fn (array $route) => [
            'company'     => $this->text($travel['company'] ?? null),
            'flight'      => $this->text($route['flight'] ?? null),
            'airplane'    => $this->text($route['airplane'] ?? null),
            'departure'   => $this->formatDateTime($route['departure'] ?? null),
            'arrival'     => $this->formatDateTime($route['arrival'] ?? null),
            'origin'      => $this->upper($route['origin'] ?? null),
            'destination' => $this->upper($route['destination'] ?? null),
            'class'       => $this->text($route['class'] ?? null),
            'scales'      => $this->text($route['scales'] ?? null),
            'family'      => $this->text($route['family'] ?? null),
            'locator'     => $this->text($travel['locator'] ?? null),
        ], $travel['routes'] ?? []);

        return [
            'logo_ses'          => $this->logo(self::LOGO_SES_PATHS),
            'os'                => $this->text($travel['os'] ?? null),
            'requester'         => $this->text(data_get($data, 'patient_request.travel_professional.name')),
            'created_at'        => $this->formatDateTime($travel['created_at'] ?? null, ' ') ?? self::FALLBACK,
            'hospital_name'     => $this->upper(data_get($data, 'patient_request.hospital_unity.name')),
            'consultation_date' => $this->formatDate(data_get($data, 'patient_request.consultation_date')) ?? self::FALLBACK,
            'specialty'         => $this->specialty(data_get($data, 'patient_request.report.specialty')),
            'doctor_name'       => $this->upper(data_get($data, 'patient_request.medical_professional.name')),
            'observation'       => $this->text($travel['description'] ?? null),
            'passengers'        => $passengers,
            'locator'           => $this->text($travel['locator'] ?? null),
            'route'             => $this->upper(trim(($travel['origin'] ?? '') . ' - ' . ($travel['destination'] ?? ''), ' -')),
            'company'           => $this->text($travel['company'] ?? null),
            'fares'             => $fares,
            'total_tariff'      => $this->money($totals['tariff']),
            'total_tax'         => $this->money($totals['tax']),
            'total'             => $this->money($totals['total']),
            'discounts'         => $discounts,
            'routes'            => $routes,
        ];
    }

    // =========================================================================
    // TABELA DE DIÁRIAS (memorando e ajuda de custo)
    // =========================================================================

    /**
     * @return array<int, array{amount: int, value: float, label: string, line: string}>
     */
    private function dailyRows(array $dailies): array
    {
        return array_map(function (array $daily) {
            $amount = (int) ($daily['amount'] ?? 0);
            $unitValue = (float) data_get($daily, 'daily_cost.value', 0);
            $name = trim((string) data_get($daily, 'daily_cost.name', ''));
            $type = $this->dailyType($daily);

            $label = trim("{$amount} {$name}");
            if ($type !== '') {
                $label .= " – {$type}";
            }

            $value = $amount * $unitValue;

            return [
                'amount' => $amount,
                'value'  => $value,
                'label'  => $label,
                'line'   => "{$amount} D= " . $this->money($value),
            ];
        }, $dailies);
    }

    /**
     * Tipo do beneficiário da diária (PAC, AC, DOA): vem do custo da diária;
     * mantém o campo antigo como reserva.
     */
    private function dailyType(array $daily): string
    {
        return trim((string) (data_get($daily, 'daily_cost.type') ?? $daily['type'] ?? ''));
    }

    private function totalValue(array $data, array $rows): float
    {
        $stored = data_get($data, 'cost_assistance.total_dailies');
        if (is_numeric($stored)) {
            return (float) $stored;
        }

        // Sem total gravado: soma das linhas (quantidade × valor unitário).
        return (float) array_sum(array_column($rows, 'value'));
    }

    /**
     * Período da consulta (mesma regra do memorando no frontend):
     * - com data de volta: ida A volta;
     * - sem data de volta: ida A (ida + maior qtd. de diárias cheias + maior qtd. de meias diárias).
     */
    private function consultationPeriod(array $travel, array $dailies): string
    {
        [$start, $end] = $this->consultationRange($travel, $dailies);

        return $start && $end
            ? $start->format('d/m/Y') . ' A ' . $end->format('d/m/Y')
            : self::FALLBACK;
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function consultationRange(array $travel, array $dailies): array
    {
        $departure = $this->parseDate($travel['departure_date'] ?? null);
        if (! $departure) {
            return [null, null];
        }

        $end = $this->parseDate($travel['return_date'] ?? null);

        if (! $end) {
            $fullDays = $this->maxAmount(array_filter($dailies, fn ($d) => $this->isOvernight($d)));
            $halfDays = $this->maxAmount(array_filter($dailies, fn ($d) => ! $this->isOvernight($d)));
            $end = $departure->copy()->addDays($fullDays + $halfDays);
        }

        return [$departure, $end];
    }

    private function isOvernight(array $daily): bool
    {
        return (bool) data_get($daily, 'daily_cost.overnight', false);
    }

    private function maxAmount(array $dailies): int
    {
        return array_reduce($dailies, fn (int $max, array $d) => max($max, (int) ($d['amount'] ?? 0)), 0);
    }

    // =========================================================================
    // TEXTOS COMPARTILHADOS
    // =========================================================================

    private function documentLabel(?string $documentNumber, int $paymentId, Carbon $now): string
    {
        $number = trim((string) $documentNumber);

        if ($number === '') {
            $number = (string) $paymentId;
        }

        // Número sem ano (ex.: "2999") recebe o ano corrente: "2999/2026".
        if (! str_contains($number, '/')) {
            $number .= '/' . $now->year;
        }

        return "{$number}-" . self::DOCUMENT_SUFFIX;
    }

    private function issueDate(Carbon $date): string
    {
        return sprintf(
            '%s, %s de %s de %d.',
            self::ISSUE_CITY,
            $date->format('d'),
            self::MONTHS[$date->month],
            $date->year
        );
    }

    /**
     * Acompanhantes da viagem do pagamento (passageiros com escort), separados por vírgula.
     */
    private function escortNames(array $passengers): string
    {
        $names = $this->collectEscortNames($passengers);

        return $names ? implode(', ', $names) : self::FALLBACK;
    }

    /**
     * Acompanhantes da viagem do pagamento; se não houver, os de todas as viagens da solicitação.
     */
    private function allEscortNames(array $data): string
    {
        $names = $this->collectEscortNames(data_get($data, 'travel.passengers') ?? []);

        if ($names === []) {
            foreach (data_get($data, 'patient_request.travels') ?? [] as $travel) {
                $names = array_merge($names, $this->collectEscortNames($travel['passengers'] ?? []));
            }
        }

        $names = array_values(array_unique($names));

        return $names ? implode(', ', $names) : self::FALLBACK;
    }

    /**
     * @return string[]
     */
    private function collectEscortNames(array $passengers): array
    {
        $names = [];

        foreach ($passengers as $passenger) {
            $name = trim((string) data_get($passenger, 'escort.name', ''));
            if (! empty($passenger['escort_id']) && $name !== '') {
                $names[] = mb_strtoupper($name);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Especialidade: chave do enum (ex.: CIRURGIA_DA_MAO) → valor ("Cirurgia da mão").
     * Se já vier o valor, ou uma chave desconhecida, exibe como está.
     */
    private function specialty(mixed $value): string
    {
        $key = mb_strtoupper(trim((string) (is_scalar($value) ? $value : '')));

        return self::SPECIALTIES[$key] ?? $this->text($value);
    }

    /**
     * 10 dígitos → (XX) XXXX-XXXX; 11 dígitos → (XX) XXXXX-XXXX.
     * Outro tamanho (sem DDD, ramal...) é exibido como foi cadastrado.
     */
    private function phone(mixed $value): string
    {
        $digits = preg_replace('/\D/', '', is_scalar($value) ? (string) $value : '');

        return match (strlen($digits)) {
            10      => sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 4), substr($digits, 6)),
            11      => sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 5), substr($digits, 7)),
            default => $this->text($value),
        };
    }

    /**
     * "N180 - DOENC RENAL EM ESTADIO FINAL".
     */
    private function cidLabel(array $data): string
    {
        $code = trim((string) data_get($data, 'patient_request.report.cid.code', ''));
        $name = trim((string) data_get($data, 'patient_request.report.cid.name', ''));
        $label = trim("{$code} - {$name}", ' -');

        return $label !== '' ? mb_strtoupper($label) : self::FALLBACK;
    }

    /**
     * "Portador do CPF n° 580.717.921-87" (ou certidão de nascimento).
     */
    private function documentLabelFor(array $person): string
    {
        $document = trim((string) ($person['document'] ?? ''));
        if ($document === '') {
            return self::FALLBACK;
        }

        $type = trim((string) ($person['document_type'] ?? 'CPF')) ?: 'CPF';
        $digits = preg_replace('/\D/', '', $document);

        if (mb_strtoupper($type) === 'CPF' && strlen($digits) === 11) {
            $document = vsprintf('%s.%s.%s-%s', [
                substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6, 3), substr($digits, 9, 2),
            ]);
        }

        return "{$type} n° {$document}";
    }

    /**
     * "RUA X, 100, APTO 1, CENTRO, CUIABÁ/MT, CEP 78000-000".
     */
    private function addressLine(array $person): string
    {
        $cityState = trim(
            trim((string) ($person['city'] ?? '')) . '/' . trim((string) ($person['state'] ?? '')),
            '/'
        );
        $cep = trim((string) ($person['cep'] ?? ''));

        $parts = array_filter([
            trim((string) ($person['address'] ?? '')),
            trim((string) ($person['number'] ?? '')),
            trim((string) ($person['complement'] ?? '')),
            trim((string) ($person['neighborhood'] ?? '')),
            $cityState,
            $cep !== '' ? "CEP {$cep}" : '',
        ], fn (string $part) => $part !== '');

        return $parts ? mb_strtoupper(implode(', ', $parts)) : self::FALLBACK;
    }

    private function beneficiaryLabel(string $type): string
    {
        return self::BENEFICIARY_TYPES[mb_strtoupper($type)] ?? mb_strtoupper($type);
    }

    /**
     * "GERALDO CESAR FERREIRA SANTOS" → ["GERALDO CESAR FERREIRA", "SANTOS"].
     *
     * @return array{0: string, 1: string}
     */
    private function splitName(string $name): array
    {
        $words = preg_split('/\s+/', mb_strtoupper(trim($name))) ?: [];
        $words = array_values(array_filter($words));

        if (count($words) <= 1) {
            return [$words[0] ?? self::FALLBACK, ''];
        }

        $lastName = array_pop($words);

        return [implode(' ', $words), $lastName];
    }

    /**
     * Sexo do paciente/acompanhante: só a primeira letra ("Masculino" → "M").
     */
    private function genderInitial(mixed $gender): string
    {
        $value = $this->text($gender);
        $value = $value === self::FALLBACK ? '' : $value;

        return $value !== '' ? mb_strtoupper(mb_substr($value, 0, 1)) : '-';
    }

    /**
     * @return array{program: string, active_project: string, nature_of_expenditure: string, source: string}
     */
    private function budget(): array
    {
        $allocation = BudgetAllocation::first();
        $budget = [];

        foreach (self::DEFAULT_BUDGET as $field => $default) {
            $value = trim((string) ($allocation?->{$field} ?? ''));
            $budget[$field] = $value !== '' ? $value : $default;
        }

        return $budget;
    }

    // =========================================================================
    // AUXILIARES DE FORMATAÇÃO
    // =========================================================================

    private function money(float $value): string
    {
        return 'R$ ' . number_format($value, 2, ',', '.');
    }

    private function text(mixed $value): string
    {
        // Campo que virou relacionamento (ex.: especialidade, companhia): usa o nome.
        if (is_array($value)) {
            $value = $value['name'] ?? $value['description'] ?? $value['sigla'] ?? null;
        }

        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text !== '' ? $text : self::FALLBACK;
    }

    private function upper(mixed $value): string
    {
        return mb_strtoupper($this->text($value));
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function formatDate(mixed $value): ?string
    {
        return $this->parseDate($value)?->format('d/m/Y');
    }

    /**
     * "15/10/2026 às 09:00" (ou com outro separador entre data e hora).
     */
    private function formatDateTime(mixed $value, string $separator = ' às '): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            $date = Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }

        return $date->format('d/m/Y') . $separator . $date->format('H:i');
    }

    // =========================================================================
    // RENDERIZAÇÃO E MESCLAGEM DE PDFs
    // =========================================================================

    private function renderView(string $view, array $data): string
    {
        return Pdf::loadView($view, $data)->setPaper('a4', 'portrait')->output();
    }

    /**
     * Mantém só os caminhos de relacionamento que existem nos models
     * (ex.: um caminho com relação renomeada é descartado em vez de lançar exceção).
     * Evita RelationNotFoundException quando um relacionamento é renomeado.
     *
     * @param string[] $paths
     * @return string[]
     */
    private function existingRelations(Model $root, array $paths): array
    {
        return array_values(array_filter($paths, function (string $path) use ($root) {
            $model = $root;

            foreach (explode('.', $path) as $segment) {
                // Accessors (Attribute) são protected: method_exists() retorna true para eles,
                // mas chamá-los de fora cai no __call e lança "undefined method".
                if (! method_exists($model, $segment) || ! $this->isPublicRelationMethod($model, $segment)) {
                    Log::debug("PDF: relacionamento [{$segment}] não existe em " . $model::class . "; ignorado ({$path}).");

                    return false;
                }

                $relation = $model->{$segment}();
                if (! $relation instanceof Relation) {
                    return false;
                }

                $model = $relation->getRelated();
            }

            return true;
        }));
    }

    private function isPublicRelationMethod(Model $model, string $method): bool
    {
        $reflection = new \ReflectionMethod($model, $method);

        return $reflection->isPublic()
            && ! $reflection->isStatic()
            && $reflection->getNumberOfRequiredParameters() === 0;
    }

    /**
     * Anexos do pagamento na ordem em que foram vinculados.
     *
     * @return array<int, array{id: int|null, content: string}>
     */
    private function paymentAttachments(Payment $payment): array
    {
        return $payment->paymentAttachments
            ->map(fn ($item) => [
                'id'      => $item->patientRequestAttachment->id ?? null,
                'content' => $item->patientRequestAttachment->archive->archive ?? '',
            ])
            ->values()
            ->toArray();
    }

    private function appendAttachmentAt(Fpdi $fpdi, array $attachments, int $index): void
    {
        if (isset($attachments[$index])) {
            $this->appendAttachment($fpdi, $attachments[$index]);
        }
    }

    /**
     * Anexo em base64 (PDF ou imagem). Falha em um anexo não interrompe o processo:
     * é registrada no log e o PDF segue sem ele.
     */
    private function appendAttachment(Fpdi $fpdi, array $attachment): void
    {
        try {
            $base64 = $attachment['content'] ?? $attachment['archive'] ?? '';
            if (empty($base64)) {
                return;
            }

            $binary = $this->isPdfBase64($base64)
                ? $this->decodeBase64($base64)
                : $this->convertImageBase64ToPdf($base64);

            $this->appendPdfFromStream($fpdi, $binary);
        } catch (Throwable $e) {
            $attachmentId = $attachment['id'] ?? 'desconhecido';
            Log::error("Falha ao mesclar anexo ID {$attachmentId}: " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
        }
    }

    private function appendPdfFromStream(Fpdi $fpdi, string $pdfContent): void
    {
        $stream = StreamReader::createByString($pdfContent);
        $pageCount = $fpdi->setSourceFile($stream);

        for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
            $templateId = $fpdi->importPage($pageNo);
            $size = $fpdi->getTemplateSize($templateId);
            $orientation = $size['width'] > $size['height'] ? 'L' : 'P';

            $fpdi->AddPage($orientation, [$size['width'], $size['height']]);
            $fpdi->useTemplate($templateId);
        }
    }

    /**
     * Imagem (base64) centralizada em uma página A4.
     */
    private function convertImageBase64ToPdf(string $imageBase64, string $margin = '15mm'): string
    {
        if (! str_starts_with($imageBase64, 'data:image')) {
            // Base64 puro: PNG começa com "iVBOR"; o resto é tratado como JPEG.
            $mime = str_starts_with(ltrim($imageBase64), 'iVBOR') ? 'image/png' : 'image/jpeg';
            $imageBase64 = "data:{$mime};base64,{$imageBase64}";
        }

        $html = <<<HTML
        <!DOCTYPE html>
        <html>
        <head>
            <style>
                @page { margin: {$margin}; }
                body { margin: 0; padding: 0; text-align: center; }
                img { max-width: 100%; max-height: 260mm; }
            </style>
        </head>
        <body>
            <img src="{$imageBase64}" />
        </body>
        </html>
        HTML;

        return Pdf::loadHTML($html)->setPaper('a4', 'portrait')->output();
    }

    private function isPdfBase64(string $base64): bool
    {
        return str_contains($base64, 'data:application/pdf') || str_starts_with(ltrim($base64), 'JVBERi0');
    }

    private function decodeBase64(string $base64): string
    {
        if (preg_match('/^data:.*;base64,/', $base64, $matches)) {
            $base64 = substr($base64, strlen($matches[0]));
        }

        return (string) base64_decode($base64);
    }

    // =========================================================================
    // IMAGENS
    // =========================================================================

    /**
     * Logo embutida em base64 (o Dompdf não precisa acessar o disco nem a rede).
     * Recebe caminhos candidatos relativos a public/ e usa o primeiro que existir;
     * se nenhum existir, registra no log quais caminhos foram procurados.
     *
     * @param string[] $relativePaths
     */
    private function logo(array $relativePaths): ?string
    {
        $key = implode('|', $relativePaths);

        if (! array_key_exists($key, $this->logoCache)) {
            $this->logoCache[$key] = $this->imageDataUri($relativePaths);
        }

        return $this->logoCache[$key];
    }

    /**
     * @param string[] $relativePaths
     */
    private function imageDataUri(array $relativePaths): ?string
    {
        foreach ($relativePaths as $relativePath) {
            $path = public_path($relativePath);

            if (is_file($path) && is_readable($path)) {
                $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $mime = $extension === 'jpg' || $extension === 'jpeg' ? 'image/jpeg' : 'image/png';

                return "data:{$mime};base64," . base64_encode((string) file_get_contents($path));
            }
        }

        Log::warning('Imagem do PDF não encontrada.', [
            'procurado_em' => array_map(fn (string $p) => public_path($p), $relativePaths),
        ]);

        return null;
    }

    // =========================================================================
    // LOCALIDADES IBGE
    // =========================================================================

    /**
     * Município/UF da unidade hospitalar. Ex.: "CURITIBA/PR" (separador "/")
     * ou "São Paulo - SP" (separador " - " com titleCase).
     */
    private function hospitalLocation(array $data, string $separator, bool $titleCase = false): string
    {
        $municipality = $this->findMunicipality(data_get($data, 'patient_request.hospital_unity.city_ibge_code'));
        $state = $this->findState(data_get($data, 'patient_request.hospital_unity.state_code'));

        $city = $municipality['nome'] ?? ($titleCase ? 'Não informada' : 'NÃO INFORMADA');
        $uf = $state['sigla'] ?? $municipality['uf_sigla'] ?? ($titleCase ? 'Não informado' : 'NÃO INFORMADO');

        return "{$city}{$separator}{$uf}";
    }

    /**
     * Município pelo código IBGE: 7 dígitos (ex.: 5103403) ou 6 dígitos sem o dígito
     * verificador, como usa o DATASUS (ex.: 510340).
     *
     * @return array{id: int, nome: string, uf_id: int, uf_sigla: string, uf_nome: string}|null
     */
    private function findMunicipality(int|string|null $cityIbgeCode): ?array
    {
        $digits = preg_replace('/\D/', '', (string) $cityIbgeCode);
        if ($digits === '' || $digits === null) {
            return null;
        }

        $code = (int) $digits;
        $municipalities = $this->municipalities();

        if (strlen($digits) === 6) {
            foreach ($municipalities as $id => $municipality) {
                if (intdiv($id, 10) === $code) {
                    return ['id' => $id] + $municipality;
                }
            }

            return null;
        }

        return isset($municipalities[$code]) ? ['id' => $code] + $municipalities[$code] : null;
    }

    /**
     * UF pelo código numérico do IBGE (ex.: 51) ou pela sigla (ex.: "MT").
     *
     * @return array{id: int, sigla: string, nome: string}|null
     */
    private function findState(int|string|null $stateCode): ?array
    {
        $value = trim((string) $stateCode);
        if ($value === '') {
            return null;
        }

        $isNumeric = ctype_digit($value);
        $sigla = mb_strtoupper($value);

        foreach ($this->municipalities() as $municipality) {
            $matches = $isNumeric
                ? $municipality['uf_id'] === (int) $value
                : $municipality['uf_sigla'] === $sigla;

            if ($matches) {
                return [
                    'id'    => $municipality['uf_id'],
                    'sigla' => $municipality['uf_sigla'],
                    'nome'  => $municipality['uf_nome'],
                ];
            }
        }

        return null;
    }

    /**
     * @return array<int, array{nome: string, uf_id: int, uf_sigla: string, uf_nome: string}>
     */
    private function municipalities(): array
    {
        if ($this->municipalities !== null) {
            return $this->municipalities;
        }

        try {
            $this->municipalities = Cache::remember(
                self::CACHE_KEY,
                now()->addDays(self::CACHE_TTL_DAYS),
                fn () => $this->fetchMunicipalities()
            );
        } catch (Throwable $e) {
            // Não grava cache vazio: a próxima chamada tenta a API de novo.
            Log::warning('Não foi possível carregar os municípios do IBGE: ' . $e->getMessage());
            $this->municipalities = [];
        }

        return $this->municipalities;
    }

    /**
     * @return array<int, array{nome: string, uf_id: int, uf_sigla: string, uf_nome: string}>
     */
    private function fetchMunicipalities(): array
    {
        $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
            ->retry(2, 500)
            ->get(self::MUNICIPALITIES_URL, ['view' => 'nivelado'])
            ->throw();

        $map = [];
        foreach ($response->json() ?? [] as $item) {
            $map[(int) $item['municipio-id']] = [
                'nome'     => (string) $item['municipio-nome'],
                'uf_id'    => (int) $item['UF-id'],
                'uf_sigla' => (string) $item['UF-sigla'],
                'uf_nome'  => (string) $item['UF-nome'],
            ];
        }

        if ($map === []) {
            throw new \RuntimeException('Resposta vazia da API de municípios do IBGE.');
        }

        return $map;
    }
}