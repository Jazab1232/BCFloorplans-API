<?php

return [
    'order_created' => [
        'label' => 'Order Created',
        'description' => 'Sent when a new order is created',
        'recipients' => ['admin', 'agent'], // Vendor removed per user feedback
        'defaults' => [
            'admin' => true,
            'agent' => true,
        ],
        'variables' => ['order_id', 'property_address', 'property_location', 'agent_name', 'agent_email', 'agent_phone', 'amount', 'scheduled_appointments', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\OrderCreated::class,
    ],
    'order_updated' => [
        'label' => 'Order Updated',
        'description' => 'Sent when an order is updated',
        'recipients' => ['admin', 'agent', 'vendor'],
        'defaults' => [
            'admin' => true,
            'agent' => true,
            'vendor' => true,
        ],
        'variables' => ['order_id', 'property_address', 'order_status', 'payment_status', 'amount', 'changes_summary', 'services_added', 'services_removed', 'services_modified', 'slots_added', 'slots_modified', 'slots_removed', 'package_change', 'notes_updated', 'price_change', 'billing_url', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\OrderUpdated::class,
    ],
    'order_cancelled' => [
        'label' => 'Order Cancelled',
        'description' => 'Sent when an order is cancelled',
        'recipients' => ['admin', 'agent', 'vendor'],
        'defaults' => [
            'admin' => true,
            'agent' => true,
            'vendor' => true,
        ],
        'variables' => ['order_id', 'property_address', 'cancellation_reason', 'cancellation_fee', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\OrderCancelled::class,
    ],
    'slot_booked' => [
        'label' => 'Slot Booked / Appointment Scheduled',
        'description' => 'Sent when a service appointment is scheduled/booked',
        'recipients' => ['vendor'], // Appointment schedule is exclusively for vendor per service booked
        'defaults' => [
            'vendor' => true,
        ],
        'variables' => ['order_id', 'property_address', 'service_name', 'schedule_date', 'schedule_time', 'vendor_name', 'vendor_number', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\SlotBooked::class,
    ],
    'slot_cancelled' => [
        'label' => 'Slot Cancelled',
        'description' => 'Sent when an individual service appointment is cancelled',
        'recipients' => ['admin', 'agent', 'vendor'],
        'defaults' => [
            'admin' => true,
            'agent' => true,
            'vendor' => true,
        ],
        'variables' => ['order_id', 'property_address', 'service_name', 'schedule_date', 'schedule_time', 'cancellation_reason', 'cancellation_fee', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\SlotCancelled::class,
    ],
    'slot_rescheduled' => [
        'label' => 'Appointment Rescheduled',
        'description' => 'Sent when a scheduled service appointment is moved to a new time',
        'recipients' => ['admin', 'agent', 'vendor'],
        'defaults' => [
            'admin' => true,
            'agent' => false,
            'vendor' => true,
        ],
        'variables' => ['order_id', 'property_address', 'service_name', 'schedule_date', 'schedule_time', 'old_date', 'old_time', 'new_date', 'new_time', 'vendor_name', 'vendor_number', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\SlotRescheduled::class,
    ],
    'booking_reminder' => [
        'label' => 'Booking Reminder',
        'description' => 'Upcoming service reminder (e.g. 24 hours before)',
        'recipients' => ['agent', 'vendor'],
        'defaults' => [
            'agent' => false,
            'vendor' => true,
        ],
        'has_timing' => true,
        'supported_units' => ['hours', 'days'],
        'default_intervals' => [
            ['value' => 24, 'unit' => 'hours'],
            ['value' => 1, 'unit' => 'hours'],
        ],
        'variables' => ['order_id', 'property_address', 'service_name', 'schedule_date', 'schedule_time', 'vendor_name', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\BookingReminder::class,
    ],
    'agent_payment_received' => [
        'label' => 'Agent Payment Received',
        'description' => 'Sent when payment is received from an agent',
        'recipients' => ['admin', 'agent'],
        'defaults' => [
            'admin' => true,
            'agent' => true,
        ],
        'variables' => ['order_id', 'property_address', 'amount', 'payment_for', 'payment_scope', 'payment_method', 'payment_date', 'invoice_number', 'receipt_url', 'agent_name', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\AgentPaymentReceived::class,
    ],
    'vendor_payment_processed' => [
        'label' => 'Vendor Payout Processed',
        'description' => 'Sent when payout to a vendor is processed successfully',
        'recipients' => ['admin', 'vendor'],
        'defaults' => [
            'admin' => true,
            'vendor' => true,
        ],
        'variables' => ['amount', 'payment_id', 'payment_date', 'transfer_id', 'service_name', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\VendorPaymentProcessed::class,
    ],
    'invoice_created' => [
        'label' => 'Invoice Created',
        'description' => 'Sent when a new invoice is generated',
        'recipients' => ['admin', 'agent'],
        'defaults' => [
            'admin' => false,
            'agent' => true,
        ],
        'variables' => ['invoice_id', 'order_id', 'amount', 'property_address', 'agent_name', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\InvoiceCreated::class,
    ],
    'password_reset' => [
        'label' => 'Password Reset',
        'description' => 'System security email for resetting user account password',
        'recipients' => ['admin', 'agent', 'vendor'],
        'defaults' => [
            'admin' => true,
            'agent' => true,
            'vendor' => true,
        ],
        'always_send' => true,
        'variables' => ['name', 'reset_link', 'organization_name', 'email', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\PasswordReset::class,
    ],
    'matterport_expiry_reminder' => [
        'label' => '3D Tour / Matterport Expiry Reminder',
        'description' => 'Sent before a 3D Tour hosting period expires (e.g. 30d, 14d, 7d, 1d)',
        'recipients' => ['admin', 'agent'],
        'defaults' => [
            'admin' => true,
            'agent' => true,
        ],
        'has_timing' => true,
        'supported_units' => ['days', 'weeks'],
        'default_intervals' => [
            ['value' => 30, 'unit' => 'days'],
            ['value' => 14, 'unit' => 'days'],
            ['value' => 7, 'unit' => 'days'],
            ['value' => 1, 'unit' => 'days'],
        ],
        'variables' => ['property_address', 'expiry_date', 'days_remaining', 'renewal_url', 'agent_name', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\MatterportExpiryReminder::class,
    ],
    'matterport_expired' => [
        'label' => '3D Tour / Matterport Expired',
        'description' => 'Sent on the day a 3D Tour hosting period expires',
        'recipients' => ['admin', 'agent'],
        'defaults' => [
            'admin' => true,
            'agent' => true,
        ],
        'variables' => ['property_address', 'expiry_date', 'renewal_url', 'agent_name', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\MatterportExpired::class,
    ],
    'matterport_renewed' => [
        'label' => '3D Tour / Matterport Hosting Renewed',
        'description' => 'Sent when a 3D Tour hosting period has been renewed successfully',
        'recipients' => ['admin', 'agent'],
        'defaults' => [
            'admin' => true,
            'agent' => true,
        ],
        'variables' => ['property_address', 'new_expiry_date', 'duration_months', 'amount', 'agent_name', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\MatterportRenewed::class,
    ],
    'service_completed' => [
        'label' => 'Service Completed',
        'description' => 'Sent to agent when an order service is marked as completed',
        'recipients' => ['admin', 'agent'],
        'defaults' => [
            'admin' => false,
            'agent' => true,
        ],
        'variables' => ['order_id', 'property_address', 'service_name', 'agent_name', 'service_url', 'completed_by', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\ServiceCompleted::class,
    ],
    'media_uploaded' => [
        'label' => 'Media Uploaded / Ready',
        'description' => 'Sent to agent when media for a service is uploaded or approved and ready',
        'recipients' => ['admin', 'agent'],
        'defaults' => [
            'admin' => false,
            'agent' => true,
        ],
        'variables' => ['order_id', 'property_address', 'service_name', 'agent_name', 'service_url', 'media_count', 'uploaded_by', 'custom_message', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\MediaUploaded::class,
    ],
    'new_print_request_submitted' => [
        'label' => 'New Print Request Submitted',
        'description' => 'Sent to admin when an agent submits a feature sheet print request',
        'recipients' => ['admin'],
        'defaults' => [
            'admin' => true,
        ],
        'variables' => ['order_id', 'property_address', 'copies', 'with_bleed', 'amount', 'additional_info', 'agent_name', 'pdf_url', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\NewPrintRequestSubmitted::class,
    ],
    'print_request_ready' => [
        'label' => 'Print Request Ready',
        'description' => 'Sent to print vendors/admin when a feature sheet print request is published and paid',
        'recipients' => ['admin', 'vendor'],
        'defaults' => [
            'admin' => true,
            'vendor' => true,
        ],
        'variables' => ['order_id', 'property_address', 'copies', 'with_bleed', 'amount', 'additional_info', 'agent_name', 'pdf_url', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\PrintRequestReady::class,
    ],
    'print_request_completed' => [
        'label' => 'Print Request Completed',
        'description' => 'Sent to agent and admin when physical printing and fulfillment is complete',
        'recipients' => ['admin', 'agent'],
        'defaults' => [
            'admin' => true,
            'agent' => true,
        ],
        'variables' => ['order_id', 'property_address', 'copies', 'with_bleed', 'additional_info', 'pdf_url', 'agent_name', 'company_name', 'company_email', 'company_phone'],
        'mailable_class' => \App\Mail\PrintRequestCompleted::class,
    ],
];
