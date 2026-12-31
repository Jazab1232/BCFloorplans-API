@extends('emails.layouts.master')

@section('content')
    <h1 style="font-size: 20px; font-weight: normal; margin: 0 0 16px; border-bottom: 1px solid #CCCCCC; padding-bottom: 16px; color: #2563EB;">
        🖨️ New Print Request Received
    </h1>

    <h2 style="font-size: 16px; font-weight: bold; margin: 20px 0 15px;">
        Hello {{ $recipientName }},
    </h2>

    @php
        $isNeedsDesign = !isset($featureSheet) && empty($printRequest->tour_file_id);
        $serviceName = $printRequest->orderService?->service?->name;
    @endphp

    <p style="font-size: 14px; margin-bottom: 20px;">
        @if($isNeedsDesign)
            An agent has booked a Design &amp; Print service that needs to be designed and printed.
        @else
            An agent has submitted a new feature sheet print request.
        @endif
    </p>

    <!-- Print Request Details -->
    <div style="background-color: #EFF6FF; padding: 20px; border-radius: 8px; border: 1px solid #BFDBFE; margin-bottom: 20px; color: #1E3A8A;">
        <h3 style="font-size: 15px; margin: 0 0 12px; color: #1E40AF; border-bottom: 1px solid #BFDBFE; padding-bottom: 8px;">Print Specifications</h3>
        <table width="100%" style="font-size: 14px; border-collapse: collapse;">
            @if($serviceName)
            <tr>
                <td style="padding: 6px 0; color: #1E40AF; font-weight: bold;" width="35%">Service:</td>
                <td style="padding: 6px 0; color: #1E3A8A; font-weight: bold;">
                    {{ $serviceName }} (Design &amp; Print)
                </td>
            </tr>
            @endif
            <tr>
                <td style="padding: 6px 0; color: #1E40AF; font-weight: bold;" width="35%">Copies:</td>
                <td style="padding: 6px 0; color: #1E3A8A; font-weight: bold;">
                    {{ $printRequest->copies }} Copies
                </td>
            </tr>
            <tr>
                <td style="padding: 6px 0; color: #1E40AF; font-weight: bold;">Bleed Margins:</td>
                <td style="padding: 6px 0; color: #1E3A8A;">
                    {{ $printRequest->with_bleed ? 'With Bleed (Print with margins)' : 'Standard (No Bleed)' }}
                </td>
            </tr>
            @if($printRequest->amount)
            <tr>
                <td style="padding: 6px 0; color: #1E40AF; font-weight: bold;">Amount:</td>
                <td style="padding: 6px 0; color: #1E3A8A;">${{ number_format($printRequest->amount, 2) }}</td>
            </tr>
            @endif
            @if(!empty($printRequest->additional_info))
            <tr>
                <td style="padding: 6px 0; color: #1E40AF; font-weight: bold;">Special Instructions:</td>
                <td style="padding: 6px 0; color: #1E3A8A;">{{ $printRequest->additional_info }}</td>
            </tr>
            @endif
        </table>
    </div>

    @if(isset($order))
    <!-- Related Order Details -->
    <div style="background-color: #F9FAFB; padding: 20px; border-radius: 8px; border: 1px solid #E5E7EB; margin-bottom: 20px;">
        <h3 style="font-size: 15px; margin: 0 0 12px; color: #111827; border-bottom: 1px solid #E5E7EB; padding-bottom: 8px;">Property & Order Details</h3>
        <table width="100%" style="font-size: 14px; border-collapse: collapse;">
            <tr>
                <td style="padding: 6px 0; color: #4B5563; font-weight: bold;" width="35%">Order ID:</td>
                <td style="padding: 6px 0; color: #111827;">#{{ $order->id }}</td>
            </tr>
            @if($order->property_address)
            <tr>
                <td style="padding: 6px 0; color: #4B5563; font-weight: bold;">Property Address:</td>
                <td style="padding: 6px 0; color: #111827;">{{ $order->property_address }}</td>
            </tr>
            @endif
            @php
                $agentObj = $order->agent ?? $printRequest->agent;
            @endphp
            @if($agentObj)
            <tr>
                <td style="padding: 6px 0; color: #4B5563; font-weight: bold;" width="35%">Agent:</td>
                <td style="padding: 6px 0; color: #111827;">{{ $agentObj->name ?? trim(($agentObj->first_name ?? '') . ' ' . ($agentObj->last_name ?? '')) }} ({{ $agentObj->email }})</td>
            </tr>
            @endif
        </table>
    </div>
    @endif

    @php
        $pdfUrl = $featureSheet?->url ?? $printRequest->tourFile?->url;
    @endphp
    @if($pdfUrl)
    <!-- PDF Link Button -->
    <div style="text-align: center; margin: 30px 0;">
        <a href="{{ $pdfUrl }}" target="_blank" style="display: inline-block; background-color: #2563EB; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 6px; font-weight: bold; font-size: 14px;">
            📄 View Feature Sheet PDF
        </a>
    </div>
    @endif

@endsection
