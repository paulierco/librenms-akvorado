@extends('layouts.librenmsv1')

@section('title', 'Akvorado — Plugin check')

@section('content')
<div class="container-fluid akv-page-shell" style="max-width:1100px;margin:0 auto">
    @include('akvorado-flow::partials.subnav', ['active' => 'plugin-check'])

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <strong>Flow diagnostics — Plugin check</strong>
            <span class="text-muted" style="font-size:12px">Checked {{ $checked_at }}</span>
        </div>
        <div class="panel-body">
            <p style="margin-bottom:12px">
                Checks each LibreNMS database table and column used by this plugin (read-only).
                <strong>{{ $ok_count }}</strong> working, <strong>{{ $fail_count }}</strong> not available.
            </p>
            <div class="table-responsive">
                <table class="table table-condensed table-striped table-hover" style="margin-bottom:0">
                    <thead>
                        <tr>
                            <th>Lookup</th>
                            <th>Table</th>
                            <th>Status</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($checks as $row)
                            <tr>
                                <td>{{ $row['name'] }}</td>
                                <td><code>{{ $row['table'] }}</code></td>
                                <td>
                                    @if($row['status'] === 'Working')
                                        <span class="label label-success">Working</span>
                                    @elseif($row['status'] === 'Optional')
                                        <span class="label label-info">Optional</span>
                                    @else
                                        <span class="label label-danger">Not available</span>
                                    @endif
                                </td>
                                <td>{{ $row['detail'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
