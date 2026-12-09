<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Helvetica', sans-serif; font-size: 9px; color: #1a1a1a; background: #fff; }
        .page { padding: 16px 20px; }
        .header-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .header-logo-cell { width: 80px; vertical-align: middle; }
        .header-logo-cell img { width: 65px; }
        .header-info-cell { vertical-align: middle; }
        .header-title-cell { text-align: right; vertical-align: top; width: 200px; }
        .company-name { font-size: 15px; font-weight: bold; color: #10213E; }
        .company-sub { font-size: 7.5px; color: #555; margin-top: 2px; }
        .report-title { font-size: 16px; font-weight: bold; color: #10213E; }
        .report-period { font-size: 10px; font-weight: bold; color: #555; margin-top: 3px; }
        .report-date { font-size: 7.5px; color: #888; margin-top: 2px; }
        hr.divider { border: none; border-top: 2.5px solid #10213E; margin: 8px 0; }
        .meta td { padding: 2px 4px; font-size: 9px; }
        .meta .k { font-weight: bold; color: #10213E; width: 120px; }
        .section-title {
            background-color: #10213E; color: white; font-size: 8.5px; font-weight: bold;
            text-transform: uppercase; letter-spacing: 0.05em; padding: 5px 10px; margin: 8px 0 4px 0;
        }
        .report-table { width: 100%; border-collapse: collapse; }
        .report-table thead th {
            background: #f0f3f8; border: 1px solid #c8cfd8; padding: 6px 5px; font-weight: bold;
            color: #10213E; font-size: 8px; text-transform: uppercase;
        }
        .report-table tbody td { border: 1px solid #d8dde5; padding: 5px 5px; font-size: 8px; vertical-align: middle; }
        .report-table tbody tr:nth-child(even) td { background-color: #f9fafc; }
        .num { text-align: right; font-family: 'Courier New', monospace; }
        .totals-row td {
            background-color: #10213E !important; color: #ffffff !important; font-weight: bold;
            font-size: 9px; border: 1px solid #10213E; padding: 7px 5px;
        }
        .vacio { text-align: center; color: #888; padding: 12px; }
    </style>
</head>
<body>
<div class="page">
    <table class="header-table">
        <tr>
            <td class="header-logo-cell">
@php
$logoSrc = $settings->logoDataUri();
@endphp
@if($logoSrc)
<img src="{{ $logoSrc }}" alt="Logo">
@endif
            </td>
            <td class="header-info-cell">
                <div class="company-name">{{ $settings->company_name }}</div>
                <div class="company-sub">
                    @if(!empty($settings->address)){{ $settings->address }}<br>@endif
                    @if(!empty($settings->phone))Tel. {{ $settings->phone }}@endif
                </div>
            </td>
            <td class="header-title-cell">
                <div class="report-title">Comisiones</div>
                <div class="report-period">{{ $periodo }}</div>
                <div class="report-date">Emitido: {{ $emitido }}</div>
            </td>
        </tr>
    </table>
    <hr class="divider">

    <table class="meta">
        <tr><td class="k">Trabajador</td><td>{{ $mecanico->name }}</td></tr>
        <tr><td class="k">Estado</td><td>{{ $mecanico->is_active ? 'Activo' : 'Inactivo' }}</td></tr>
        <tr><td class="k">Periodo consultado</td><td>{{ $periodo }}</td></tr>
    </table>

    <div class="section-title">Detalle de comisiones</div>
    <table class="report-table">
        <thead>
            <tr>
                <th>Fecha</th>
                <th>Folio</th>
                <th>Concepto</th>
                <th>Modelo</th>
                <th class="num">Base</th>
                <th class="num">Tasa</th>
                <th class="num">Comisión</th>
            </tr>
        </thead>
        <tbody>
        @forelse($filas as $f)
            <tr>
                <td>{{ $f['fecha'] }}</td>
                <td>{{ $f['folio'] }}</td>
                <td>{{ $f['concepto'] }}</td>
                <td>{{ $f['modelo'] === 'fija' ? 'Fija' : 'Histórica' }}</td>
                <td class="num">{{ $f['base'] !== null ? number_format($f['base'], 2) : '' }}</td>
                <td class="num">{{ $f['tasa'] !== null ? number_format($f['tasa'], 2).'%' : '' }}</td>
                <td class="num">{{ number_format($f['importe'], 2) }}</td>
            </tr>
        @empty
            <tr><td class="vacio" colspan="7">Sin comisiones en el periodo.</td></tr>
        @endforelse
        </tbody>
        <tfoot>
            <tr class="totals-row">
                <td colspan="6">Total comisiones fijas</td>
                <td class="num">{{ number_format($totales['comision_fija'], 2) }}</td>
            </tr>
            <tr class="totals-row">
                <td colspan="6">Total comisiones históricas</td>
                <td class="num">{{ number_format($totales['comision_historica'], 2) }}</td>
            </tr>
            <tr class="totals-row">
                <td colspan="6">Total general</td>
                <td class="num">{{ number_format($totales['comision_total'], 2) }}</td>
            </tr>
        </tfoot>
    </table>
</div>
</body>
</html>
