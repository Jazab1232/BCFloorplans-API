<?php

namespace Tests\Unit;

use App\Jobs\SyncOrderCalendarEvents;
use App\Models\Agent;
use App\Models\Order;
use App\Models\OrderArea;
use App\Models\OrderService;
use App\Models\OrderSlot;
use App\Models\Organization;
use App\Models\OrganizationDomain;
use App\Models\ProductOption;
use App\Models\Property;
use App\Models\Service;
use App\Models\Vendor;
use ReflectionMethod;
use Tests\TestCase;

class SyncOrderCalendarEventsTest extends TestCase
{
    public function test_vendor_calendar_event_includes_all_required_details_and_vendor_link(): void
    {
        $org = new Organization();
        $org->id = 1;
        $org->is_whitelabel = true;
        $org->domain = 'bcfloorplans.com';
        $org->setRelation('domains', collect([
            new OrganizationDomain(['domain' => 'team.bcfloorplans.com', 'portal_type' => 'vendor']),
            new OrganizationDomain(['domain' => 'my.bcfloorplans.com', 'portal_type' => 'agent']),
        ]));

        $agent = new Agent();
        $agent->first_name = 'Jane';
        $agent->last_name = 'Realtor';
        $agent->email = 'secret-agent@example.com';
        $agent->primary_phone = '';
        $agent->secondary_phone = '604-555-0199';
        $agent->notes = 'Prefers text updates before arrival';

        $property = new Property();
        $property->address = '742 Evergreen Terrace';
        $property->suite = '305';
        $property->city = 'Vancouver';
        $property->province = 'BC';
        $property->postal_code = 'V6B 1A1';
        $property->country = 'Canada';
        $property->square_footage = 1850;

        $vendor = new Vendor();
        $vendor->id = 42;
        $vendor->uuid = 'vendor-uuid-42';
        $vendor->first_name = 'Bob';
        $vendor->last_name = 'Photographer';

        $service = new Service();
        $service->id = 7;
        $service->name = '2D Floor Plan';

        $option = new ProductOption();
        $option->title = '2D Floor Plan (Up to 2000 sqft)';

        $orderService = new OrderService();
        $orderService->service_id = 7;
        $orderService->vendor_id = 'vendor-uuid-42';
        $orderService->add_ons = [
            ['title' => 'Rush 24h Delivery', 'amount' => 50],
            ['title' => '2D + 3D Upgrade', 'amount' => 75],
        ];
        $orderService->setRelation('service', $service);
        $orderService->setRelation('option', $option);

        $otherVendorService = new OrderService();
        $otherVendorService->service_id = 7;
        $otherVendorService->vendor_id = 'vendor-uuid-99';
        $otherVendorService->add_ons = [
            ['title' => 'Should Not Appear', 'amount' => 10],
        ];
        $otherVendorService->setRelation('service', $service);

        $area1 = new OrderArea(['type' => 'Main Level', 'footage' => 1100]);
        $area2 = new OrderArea(['type' => 'Upper Level', 'footage' => 750]);

        $slot = new OrderSlot();
        $slot->id = 100;
        $slot->service_id = 7;
        $slot->vendor_id = 42;
        $slot->date = '2026-12-10';
        $slot->start_time = '10:00:00';
        $slot->end_time = '11:30:00';
        $slot->setRelation('service', $service);
        $slot->setRelation('vendor', $vendor);

        $order = new Order();
        $order->id = 500;
        $order->uuid = 'ord-bcf-uuid-500';
        $order->notes = [['note' => 'Lockbox code is 4321']];
        $order->meta = [
            'site_contact_name' => 'Pat Homeowner',
            'site_contact_phone' => '604-555-0144',
            'floorplan_areas' => ['Detached Garage', 'Covered Patio'],
        ];
        $order->setRelation('organization', $org);
        $order->setRelation('agent', $agent);
        $order->setRelation('property', $property);
        $order->setRelation('services', collect([$otherVendorService, $orderService]));
        $order->setRelation('areas', collect([$area1, $area2]));
        $order->setRelation('slots', collect([$slot]));

        $job = new SyncOrderCalendarEvents($order->id);

        $locationMethod = new ReflectionMethod(SyncOrderCalendarEvents::class, 'resolveEventLocation');
        $locationMethod->setAccessible(true);
        $location = $locationMethod->invoke($job, $order);

        $descMethod = new ReflectionMethod(SyncOrderCalendarEvents::class, 'buildVendorInstructionDescriptionForSlot');
        $descMethod->setAccessible(true);
        $desc = $descMethod->invoke($job, $order, $slot, $vendor);

        // Agent phone shown, email NOT shown
        $this->assertStringContainsString('Agent Phone: 604-555-0199', $desc);
        $this->assertStringNotContainsString('secret-agent@example.com', $desc);

        // Vendor bcfloorplans order link (NOT admin tojuco link)
        $this->assertStringContainsString('https://team.bcfloorplans.com/dashboard/orders/ord-bcf-uuid-500', $desc);
        $this->assertStringNotContainsString('tojuco.com', $desc);

        // Service for specific vendor, added extras, and all areas to be measured
        $this->assertStringContainsString('Service: 2D Floor Plan (Up to 2000 sqft)', $desc);
        $this->assertStringContainsString('Added Extras: Rush 24h Delivery, 2D + 3D Upgrade', $desc);
        $this->assertStringNotContainsString('Should Not Appear', $desc);
        $this->assertStringContainsString('Areas to Measure: Main Level (1100 sqft), Upper Level (750 sqft)', $desc);
        $this->assertStringContainsString('Other Areas to Measure: Detached Garage, Covered Patio', $desc);

        // Full address including suite number
        $this->assertStringContainsString('742 Evergreen Terrace, Suite 305, Vancouver, BC V6B 1A1, Canada', $location);
        $this->assertStringContainsString('Address: 742 Evergreen Terrace, Suite 305, Vancouver, BC V6B 1A1, Canada', $desc);
        $this->assertStringContainsString('Suite Number: 305', $desc);

        // Square footage, site contact, appointment notes, agent notes
        $this->assertStringContainsString('Square Footage: 1850 sqft', $desc);
        $this->assertStringContainsString('Site Contact: Pat Homeowner', $desc);
        $this->assertStringContainsString('Site Contact Phone: 604-555-0144', $desc);
        $this->assertStringContainsString('Appointment Note: Lockbox code is 4321', $desc);
        $this->assertStringContainsString('Agent Note: Prefers text updates before arrival', $desc);

        // Agent calendar event also uses agent portal URL instead of admin tojuco URL
        $agentDescMethod = new ReflectionMethod(SyncOrderCalendarEvents::class, 'buildAgentInstructionDescriptionForSlot');
        $agentDescMethod->setAccessible(true);
        $agentDesc = $agentDescMethod->invoke($job, $order, $slot);
        $this->assertStringContainsString('https://my.bcfloorplans.com/dashboard/orders/ord-bcf-uuid-500', $agentDesc);
        $this->assertStringNotContainsString('tojuco.com', $agentDesc);
    }
}
