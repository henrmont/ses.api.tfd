<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Ordem de Passagem — TFD/MT</title>
    <style>
        @page {
            size: A4 portrait;
        }

        /* No Dompdf a margem do <html> é a margem da página. */
        html {
            margin: 12mm;
        }

        body, p, div, table, td, th {
            margin: 0;
            padding: 0;
        }

        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 7.5pt;
            line-height: 1.3;
            color: #333333;
        }

        .frame {
            border: 1px solid #999999;
            padding: 8px 12px 14px 12px;
        }

        /* ---------- Cabeçalho ---------- */
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }

        .header-table td {
            vertical-align: middle;
        }

        .header-logo {
            width: 38mm;
        }

        .header-logo img {
            width: 34mm;
        }

        .header-text {
            font-size: 7pt;
            line-height: 1.8;
        }

        .status-bar {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid #dddddd;
            margin-bottom: 6px;
        }

        .status-bar td {
            padding: 4px 6px;
            font-size: 7.5pt;
        }

        .status-bar strong {
            font-size: 9.5pt;
            color: #333333;
        }

        /* ---------- Seções ---------- */
        .section-title {
            font-size: 11pt;
            font-weight: bold;
            color: #666666;
            margin: 14px 0 4px 4px;
        }

        .grid {
            width: 100%;
            border-collapse: collapse;
        }

        .grid th {
            text-align: left;
            font-size: 6.8pt;
            font-weight: bold;
            color: #c00000;
            padding: 3px 4px;
            border-bottom: 1px solid #c00000;
        }

        .grid td {
            padding: 5px 4px;
            border-bottom: 1px solid #dddddd;
            vertical-align: middle;
        }

        .grid .label {
            font-size: 6.8pt;
            font-weight: bold;
            color: #c00000;
            border-bottom: 1px solid #c00000;
            padding-top: 4px;
        }

        .grid .plain-label {
            color: #333333;
            font-weight: normal;
            border-bottom: 1px solid #dddddd;
        }

        .nested {
            width: 96%;
            margin: 4px 0 0 2%;
        }

        .empty-row {
            text-align: center;
            color: #777777;
        }
    </style>
</head>
<body>

    <div class="frame">

        {{-- CABEÇALHO --}}
        <table class="header-table">
            <tr>
                <td class="header-logo">
                    @if ($doc['logo_ses'])
                        <img src="{{ $doc['logo_ses'] }}" alt="SES - Governo de Mato Grosso">
                    @endif
                </td>
                <td class="header-text">
                    SECRETARIA DE ESTADO DE SAÚDE DE MATO GROSSO - SES<br>
                    Solicitante: {{ $doc['requester'] }}
                </td>
            </tr>
        </table>

        <table class="status-bar">
            <tr>
                <td style="width: 50%;">OS: <strong>{{ $doc['os'] }}</strong></td>
                <td style="width: 50%;">Data: <strong>{{ $doc['created_at'] }}</strong></td>
            </tr>
        </table>

        {{-- DETALHES DA REQUISIÇÃO --}}
        <div class="section-title">Detalhes da requisição</div>
        <table class="grid">
            <tr>
                <td class="label" style="width: 50%;">Hospital</td>
                <td class="label" style="width: 50%;">Data Consulta</td>
            </tr>
            <tr>
                <td>{{ $doc['hospital_name'] }}</td>
                <td>{{ $doc['consultation_date'] }}</td>
            </tr>
            <tr>
                <td class="label">Especialidade</td>
                <td class="label">Médico Autorizador</td>
            </tr>
            <tr>
                <td>{{ $doc['specialty'] }}</td>
                <td>{{ $doc['doctor_name'] }}</td>
            </tr>
            <tr>
                <td class="label plain-label" colspan="2">Observações</td>
            </tr>
            <tr>
                <td colspan="2">{{ $doc['observation'] }}</td>
            </tr>
        </table>

        {{-- PASSAGEIROS --}}
        <div class="section-title">Passageiros</div>
        <table class="grid">
            <tr>
                <th style="width: 31%;">Nome</th>
                <th style="width: 27%;">Sobrenome</th>
                <th style="width: 12%;">Tipo</th>
                <th style="width: 12%;">Sexo</th>
                <th style="width: 18%;">Assentos</th>
            </tr>
            @foreach ($doc['passengers'] as $passenger)
                <tr>
                    <td>{{ $passenger['first_name'] }}</td>
                    <td>{{ $passenger['last_name'] }}</td>
                    <td>{{ $passenger['type'] }}</td>
                    <td>{{ $passenger['gender'] }}</td>
                    <td>{{ $passenger['seat'] }}</td>
                </tr>
            @endforeach
            @if (count($doc['passengers']) === 0)
                <tr>
                    <td colspan="5" class="empty-row">Nenhum passageiro vinculado.</td>
                </tr>
            @endif
        </table>

        {{-- RESERVAS AÉREAS --}}
        <div class="section-title">Reservas Aéreas</div>
        <table class="grid">
            <tr>
                <th style="width: 25%;">Localizador</th>
                <th style="width: 35%;">Trecho</th>
                <th style="width: 20%;">Companhia</th>
                <th style="width: 20%;">Data da Reserva</th>
            </tr>
            <tr>
                <td>{{ $doc['locator'] }}</td>
                <td>{{ $doc['route'] }}</td>
                <td>{{ $doc['company'] }}</td>
                <td>{{ $doc['created_at'] }}</td>
            </tr>
        </table>

        <table class="grid nested">
            <tr>
                <th style="width: 25%;">Tipo</th>
                <th style="width: 25%;">Tarifa</th>
                <th style="width: 25%;">Tx Emb.</th>
                <th style="width: 25%;">Total</th>
            </tr>
            @foreach ($doc['fares'] as $fare)
                <tr>
                    <td>{{ $fare['type'] }}</td>
                    <td>{{ $fare['tariff'] }}</td>
                    <td>{{ $fare['tax'] }}</td>
                    <td>{{ $fare['total'] }}</td>
                </tr>
            @endforeach
            <tr>
                <td></td>
                <td>{{ $doc['total_tariff'] }}</td>
                <td>{{ $doc['total_tax'] }}</td>
                <td>{{ $doc['total'] }}</td>
            </tr>
        </table>

        {{-- DESCONTOS --}}
        <div class="section-title">Descontos Aplicados</div>
        <table class="grid">
            <tr>
                <th>Desconto Tarifa %</th>
            </tr>
            @foreach ($doc['discounts'] as $discount)
                <tr>
                    <td>{{ $discount }}</td>
                </tr>
            @endforeach
            @if (count($doc['discounts']) === 0)
                <tr>
                    <td>Nenhum desconto aplicado.</td>
                </tr>
            @endif
        </table>

        {{-- TRECHOS --}}
        <div class="section-title">Trechos</div>
        <table class="grid">
            <tr>
                <th>Companhia</th>
                <th>Voo</th>
                <th>Avião</th>
                <th>Saída</th>
                <th>Chegada</th>
                <th>Origem</th>
                <th>Destino</th>
                <th>Classe</th>
                <th>Escalas</th>
                <th>Família / Bagagem</th>
                <th>Loc Cia</th>
            </tr>
            @foreach ($doc['routes'] as $route)
                <tr>
                    <td>{{ $route['company'] }}</td>
                    <td>{{ $route['flight'] }}</td>
                    <td>{{ $route['airplane'] }}</td>
                    <td>{{ $route['departure'] ?? '-' }}</td>
                    <td>{{ $route['arrival'] ?? '-' }}</td>
                    <td>{{ $route['origin'] }}</td>
                    <td>{{ $route['destination'] }}</td>
                    <td>{{ $route['class'] }}</td>
                    <td>{{ $route['scales'] }}</td>
                    <td>{{ $route['family'] }}</td>
                    <td>{{ $route['locator'] }}</td>
                </tr>
            @endforeach
            @if (count($doc['routes']) === 0)
                <tr>
                    <td colspan="11" class="empty-row">Nenhum trecho cadastrado.</td>
                </tr>
            @endif
        </table>

        {{-- TOTAL GERAL --}}
        <div class="section-title">Total Geral</div>
        <table class="grid">
            <tr>
                <th style="width: 50%;">Aéreo</th>
                <th style="width: 50%;">Total Geral</th>
            </tr>
            <tr>
                <td>{{ $doc['total'] }}</td>
                <td>{{ $doc['total'] }}</td>
            </tr>
        </table>

    </div>

</body>
</html>