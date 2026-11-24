@extends('layouts.app')

@section('title', 'Employer Membership Report')

@section('page-heading', 'Employer Membership Report')

@section('page-subheading')
Membership totals, status distribution and nil contributors by employer
@endsection


@push('styles')

<link
    rel="stylesheet"
    href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css"
>

<style>

    .summary-card {
        border: 0;
        box-shadow: 0 2px 10px rgba(0, 0, 0, .05);
        height: 100%;
    }

    .summary-card .card-body {
        min-height: 95px;
    }

    .summary-value {
        font-size: 24px;
        font-weight: 600;
    }

    .report-table th {
        white-space: nowrap;
    }

    .report-table td {
        vertical-align: middle;
    }

    div.dataTables_processing {
        background: #fff;
        border: 1px solid #e9ecef;
        border-radius: 6px;
        padding: 12px 20px;
        box-shadow: 0 4px 15px rgba(0, 0, 0, .08);
    }

</style>

@endpush


@section('content')

@include('pensions-administration.partials.navigation')


{{-- =========================================================
     SUMMARY
========================================================= --}}

<div class="row g-3 mb-4">

    <div class="col-xl-3 col-lg-4 col-md-6">

        <div class="card summary-card">

            <div class="card-body">

                <p class="text-muted mb-1">
                    Total Members
                </p>

                <div class="summary-value">

                    {{
                        number_format(
                            $summary[
                                'total_members'
                            ]
                        )
                    }}

                </div>

            </div>

        </div>

    </div>


    <div class="col-xl-3 col-lg-4 col-md-6">

        <div class="card summary-card">

            <div class="card-body">

                <p class="text-muted mb-1">
                    Active
                </p>

                <div class="summary-value text-success">

                    {{
                        number_format(
                            $summary[
                                'active_members'
                            ]
                        )
                    }}

                </div>

            </div>

        </div>

    </div>


    <div class="col-xl-3 col-lg-4 col-md-6">

        <div class="card summary-card">

            <div class="card-body">

                <p class="text-muted mb-1">
                    Exited
                </p>

                <div class="summary-value">

                    {{
                        number_format(
                            $summary[
                                'exited_members'
                            ]
                        )
                    }}

                </div>

            </div>

        </div>

    </div>


    <div class="col-xl-3 col-lg-4 col-md-6">

        <div class="card summary-card">

            <div class="card-body">

                <p class="text-muted mb-1">
                    Inactive
                </p>

                <div class="summary-value text-secondary">

                    {{
                        number_format(
                            $summary[
                                'inactive_members'
                            ]
                        )
                    }}

                </div>

            </div>

        </div>

    </div>


    <div class="col-xl-3 col-lg-4 col-md-6">

        <div class="card summary-card">

            <div class="card-body">

                <p class="text-muted mb-1">
                    Suspended
                </p>

                <div class="summary-value text-danger">

                    {{
                        number_format(
                            $summary[
                                'suspended_members'
                            ]
                        )
                    }}

                </div>

            </div>

        </div>

    </div>


    <div class="col-xl-3 col-lg-4 col-md-6">

        <div class="card summary-card">

            <div class="card-body">

                <p class="text-muted mb-1">
                    Waiting Approval
                </p>

                <div class="summary-value text-warning">

                    {{
                        number_format(
                            $summary[
                                'waiting_approval_members'
                            ]
                        )
                    }}

                </div>

            </div>

        </div>

    </div>


    <div class="col-xl-3 col-lg-4 col-md-6">

        <div class="card summary-card">

            <div class="card-body">

                <p class="text-muted mb-1">
                    Deferred
                </p>

                <div class="summary-value text-info">

                    {{
                        number_format(
                            $summary[
                                'deferred_members'
                            ]
                        )
                    }}

                </div>

            </div>

        </div>

    </div>

</div>



{{-- Monthly active and contributing membership --}}
<div class="card mb-4">
    <div class="card-body">
        <h4 class="header-title mb-2">Monthly Active and Contributing Membership</h4>
        <p class="text-muted mb-3">Select a reporting month to view current active memberships eligible by that month and their contributions. Historical active status is not reconstructed.</p>
        <div class="row g-3 align-items-end mb-3">
            <div class="col-md-3"><label class="form-label" for="monthly-report-month">Reporting Month</label><input type="month" id="monthly-report-month" class="form-control" value="{{ now()->format('Y-m') }}"></div>
            <div class="col-md-6">
                <label class="form-label" for="monthly-report-employer">Employer</label>
                <select id="monthly-report-employer" class="form-select">
                    <option value="">All Employers (Fund Total)</option>
                    @foreach($reportEmployers as $reportEmployer)
                        <option value="{{ $reportEmployer->id }}">{{ $reportEmployer->name }} ({{ $reportEmployer->employer_number ?: 'No number' }})</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3"><div class="d-flex gap-2"><button type="button" id="monthly-report-apply" class="btn btn-primary flex-fill">View Report</button><button type="button" id="monthly-report-export" class="btn btn-success flex-fill"><i class="mdi mdi-file-excel-outline me-1"></i>Export Excel</button></div></div>
        </div>
        <div id="monthly-report-error" class="alert alert-danger d-none"></div>
        <div class="row g-3 mb-3">
            <div class="col-md-3"><div class="card bg-light h-100"><div class="card-body"><p class="text-muted mb-1">Active Members</p><h3 id="monthly-active-total" class="mb-0">—</h3></div></div></div>
            <div class="col-md-3"><div class="card bg-light h-100"><div class="card-body"><p class="text-muted mb-1">Contributing Members</p><h3 id="monthly-contributing-total" class="mb-0 text-success">—</h3></div></div></div>
            <div class="col-md-3"><div class="card bg-light h-100"><div class="card-body"><p class="text-muted mb-1">Non-Contributing Members</p><h3 id="monthly-noncontributing-total" class="mb-0">—</h3></div></div></div>
            <div class="col-md-3"><div class="card bg-light h-100"><div class="card-body"><p class="text-muted mb-1">Contribution Rate</p><h3 id="monthly-rate-total" class="mb-0">—</h3></div></div></div>
        </div>
        <div class="table-responsive">
            <table id="monthly-membership-table" class="table table-bordered table-striped table-hover report-table w-100">
                <thead><tr><th>PENERP Employer No.</th><th>PenAd Employer No.</th><th>Fundworx Employer No.</th><th>Employer</th><th>Active</th><th>Contributing</th><th>Non-Contributing</th><th>Contribution Rate</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

{{-- =========================================================
     EMPLOYER TABLE
========================================================= --}}

<div class="card">

    <div class="card-body">

        <div class="mb-3">

            <h4 class="header-title mb-1">
                Membership by Employer
            </h4>

            <p class="text-muted mb-0">
                Click any membership count to view the underlying members.
                Nil Contributors are active members who did not contribute in
                that employer's latest contribution period.
            </p>

        </div>


        <div id="employer-membership-error" class="alert alert-danger d-none" role="alert"></div>

        <div class="table-responsive">

            <table
                id="employer-membership-table"
                class="
                    table
                    table-bordered
                    table-striped
                    table-hover
                    report-table
                    w-100
                "
            >

                <thead>

                    <tr>

                        <th>
                            PENERP Employer No.
                        </th>

                        <th>
                            PenAd Employer No.
                        </th>

                        <th>
                            Fundworx Employer No.
                        </th>

                        <th>
                            Employer
                        </th>

                        <th>
                            Total
                        </th>

                        <th>
                            Active
                        </th>

                        <th>
                            Inactive
                        </th>

                        <th>
                            Exited
                        </th>

                        <th>
                            Suspended
                        </th>

                        <th>
                            Waiting Approval
                        </th>

                        <th>
                            Deferred
                        </th>

                        <th>
                            Nil Contributors
                        </th>

                        <th>
                            Latest Contribution Period
                        </th>

                        <th>
                            Action
                        </th>

                    </tr>

                </thead>


                <tbody></tbody>

            </table>

        </div>

    </div>

</div>

@endsection


@push('scripts')

<script
    src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"
></script>

<script
    src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"
></script>


<script>

$(document).ready(function () {

    const monthlyUrl = @json(route('pensions-administration.updates.reports.employer-membership.data'));
    const monthlyNumber = new Intl.NumberFormat('en-GB');
    let appliedMonth = $('#monthly-report-month').val();
    let appliedEmployer = '';
    let monthlyTable = null;
    function initialiseMonthlyTable() {
    monthlyTable = $('#monthly-membership-table').DataTable({
        processing: true, serverSide: true, deferRender: true, pageLength: 25, searchDelay: 500,
        ajax: {
            url: monthlyUrl, type: 'GET', timeout: 60000,
            data: function (d) { d.report = 'monthly'; d.month = appliedMonth; d.employer_id = appliedEmployer; },
            error: function (xhr, status) {
                $('#monthly-report-error').removeClass('d-none').text(status === 'timeout' ? 'The monthly report timed out.' : 'Unable to load monthly membership data (HTTP ' + (xhr.status || 'network error') + ').');
            }
        },
        columns: [
            {data: 'employer_number'}, {data: 'penad_employer_number'}, {data: 'fundworx_employer_number'},
            {data: 'employer_name'}, {data: 'active_members', orderable: false},
            {data: 'contributing_members', orderable: false}, {data: 'non_contributing_members', orderable: false},
            {data: 'contribution_rate', orderable: false}
        ],
        order: [[3, 'asc']],
        language: {processing: 'Loading monthly membership...', searchPlaceholder: 'Employer number or name...'}
    });
    }

    $('#monthly-report-export').on('click', function () {
        const month = $('#monthly-report-month').val();
        if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(month)) {
            $('#monthly-report-error').removeClass('d-none').text('Select a valid reporting month.');
            return;
        }
        const employer = $('#monthly-report-employer').val() || '';
        const params = new URLSearchParams({report: 'monthly_export', month: month});
        if (employer) params.set('employer_id', employer);
        window.location.href = monthlyUrl + (monthlyUrl.includes('?') ? '&' : '?') + params.toString();
    });

    $('#monthly-report-apply').on('click', function () {
        const chosen = $('#monthly-report-month').val();
        if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(chosen)) { $('#monthly-report-error').removeClass('d-none').text('Select a valid reporting month.'); return; }
        appliedMonth = chosen;
        appliedEmployer = $('#monthly-report-employer').val() || '';
        $('#monthly-report-error').addClass('d-none').text('');
        $('#monthly-active-total, #monthly-contributing-total, #monthly-noncontributing-total, #monthly-rate-total').text('—');
        loadMonthlySummary();
    });
    function loadMonthlySummary() {
        $.getJSON(monthlyUrl, {report: 'monthly_summary', month: appliedMonth, employer_id: appliedEmployer})
            .done(function (data) {
                $('#monthly-active-total').text(monthlyNumber.format(data.active_members));
                $('#monthly-contributing-total').text(monthlyNumber.format(data.contributing_members));
                $('#monthly-noncontributing-total').text(monthlyNumber.format(data.non_contributing_members));
                $('#monthly-rate-total').text(Number(data.contribution_rate).toFixed(2) + '%');
            }).fail(function () { $('#monthly-report-error').removeClass('d-none').text('Unable to load monthly membership totals.'); })
            .always(function () { if (monthlyTable) { monthlyTable.ajax.reload(); } else { initialiseMonthlyTable(); } });
    }
    loadMonthlySummary();



    $('#employer-membership-table')
        .on('preXhr.dt', function () { $('#employer-membership-error').addClass('d-none').text(''); })
        .on('error.dt', function (e, settings, techNote, message) {
            $('#employer-membership-error').removeClass('d-none').text('Unable to display employer records: ' + message);
        })
        .DataTable({

            processing:
                true,

            serverSide:
                true,

            deferRender:
                true,

            pageLength:
                25,

            searchDelay:
                500,

            lengthMenu: [
                [
                    10,
                    25,
                    50,
                    100
                ],
                [
                    10,
                    25,
                    50,
                    100
                ]
            ],

            ajax: {

                url:
                    @json(
                        route(
                            'pensions-administration.updates.reports.employer-membership.data'
                        )
                    ),

                type: 'GET',
                timeout: 60000,
                error: function (xhr, textStatus) {
                    const message = textStatus === 'timeout'
                        ? 'The employer report request timed out. Please try again or contact ICT.'
                        : 'Unable to load employer records (HTTP ' + (xhr.status || 'network error') + '). Please check the server logs.';
                    $('#employer-membership-error').removeClass('d-none').text(message);
                    $('#employer-membership-table_processing').hide();
                }

            },

            columns: [

                {
                    data:
                        'employer_number'
                },

                {
                    data:
                        'penad_employer_number'
                },

                {
                    data:
                        'fundworx_employer_number'
                },

                {
                    data:
                        'employer_name'
                },

                {
                    data:
                        'total_members'
                },

                {
                    data:
                        'active_members'
                },

                {
                    data:
                        'inactive_members'
                },

                {
                    data:
                        'exited_members'
                },

                {
                    data:
                        'suspended_members'
                },

                {
                    data:
                        'waiting_approval_members'
                },

                {
                    data:
                        'deferred_members'
                },

                /*
                |--------------------------------------------------------------------------
                | Nil Contributors
                |--------------------------------------------------------------------------
                */

                {
                    data:
                        'nil_contributors',

                    orderable:
                        false,

                    searchable:
                        false
                },

                /*
                |--------------------------------------------------------------------------
                | Latest Contribution Period
                |--------------------------------------------------------------------------
                */

                {
                    data:
                        'latest_period',

                    orderable:
                        false,

                    searchable:
                        false
                },

                {
                    data:
                        'action',

                    orderable:
                        false,

                    searchable:
                        false
                }

            ],

            order: [
                [
                    3,
                    'asc'
                ]
            ],

            language: {

                processing:
                    '<span class="spinner-border spinner-border-sm me-2"></span> Loading employers...',

                search:
                    'Search:',

                searchPlaceholder:
                    'Employer number or name...',

                lengthMenu:
                    'Show _MENU_ employers',

                info:
                    'Showing _START_ to _END_ of _TOTAL_ employers',

                infoEmpty:
                    'No employers found',

                zeroRecords:
                    'No matching employers found'

            }

        });

});

</script>

@endpush