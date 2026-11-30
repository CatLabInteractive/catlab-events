<?php

namespace Tests\Integration;

use App\Models\Order;
use App\Services\EmailTemplates;
use App\Models\Organisation;
use Tests\Integration\Concerns\CreatesEventFixtures;

/**
 * The confirmation mail offers to invite teammates, instead of telling the
 * buyer to fill in the team page.
 */
class ConfirmationMailInviteTest extends IntegrationTestCase
{
    use CreatesEventFixtures;

    /** @return Order a paid guest order with a team, confirmation mail sent */
    private function confirmedTeamOrder(): Order
    {
        $event = $this->createEvent($this->createOrganisation());
        $event->requires_team = true;
        $event->save();
        $category = $this->createTicketCategory($event, 15.0);
        $this->createUser();

        $this->post("/events/{$event->id}/register", [
            'category' => $category->id,
            'email' => 'guest@example.test',
            'team' => 'De Slimmeriken',
        ])->assertRedirect();

        $order = Order::query()->firstOrFail();
        $this->catlabApi->orderStatus = 'ACCEPTED';
        $this->get("/orders/{$order->id}/sync?sig=" . $order->syncSignature())->assertStatus(200);

        return $order->fresh();
    }

    public function testConfirmationMailOffersTheInvitationBelowThePreparation()
    {
        $order = $this->confirmedTeamOrder();

        $this->assertNotEmpty($this->catlabApi->sendEmailCalls);
        $body = $this->catlabApi->sendEmailCalls[0]['body'];

        $this->assertStringNotContainsString('Stel de leden van je team in', $body);
        $this->assertStringContainsString('Nodig je teamgenoten uit', $body);
        $this->assertStringContainsString(e($order->getInviteUrl()), $body);
        $this->assertGreaterThan(strpos($body, 'Voorbereiding'), strpos($body, 'Nodig je teamgenoten uit'));
    }

    public function testOrderWithoutATeamGetsNoInvitationLine()
    {
        $event = $this->createEvent($this->createOrganisation());
        $category = $this->createTicketCategory($event, 15.0);
        $this->createUser();

        $this->post("/events/{$event->id}/register", [
            'category' => $category->id,
            'email' => 'guest@example.test',
        ])->assertRedirect();

        $order = Order::query()->firstOrFail();
        $this->assertNull($order->group_id);
        $this->catlabApi->orderStatus = 'ACCEPTED';
        $this->get("/orders/{$order->id}/sync?sig=" . $order->syncSignature())->assertStatus(200);

        $this->assertNotEmpty($this->catlabApi->sendEmailCalls);
        $body = $this->catlabApi->sendEmailCalls[0]['body'];
        $this->assertStringContainsString('Voorbereiding', $body);
        $this->assertStringNotContainsString('Nodig je teamgenoten uit', $body);
    }

    /**
     * An admin-registered guest team has no buyer: its thanks page has no
     * invitation form, so the mail must not link there.
     */
    public function testAdminRegisteredGuestTeamGetsNoInvitationLine()
    {
        $organisation = $this->createOrganisation();
        $event = $this->createEvent($organisation);
        $event->requires_team = true;
        $event->save();
        $category = $this->createTicketCategory($event, 10.0);
        $admin = $this->createUser();
        $admin->admin = true;
        $admin->save();
        $organisation->users()->attach($admin, [ 'role' => Organisation::ROLE_ADMIN ]);

        $this->actingAs($admin)->post("/admin/events/{$event->id}/guests", [
            'name' => 'De Gasten',
            'email' => 'gasten@example.test',
            'ticketCategory' => $category->id
        ])->assertRedirect();

        $order = Order::query()->firstOrFail();
        $this->assertTrue($order->isGuest());
        $this->assertNotNull($order->group_id);
        $this->assertNull($order->user_id);
        $this->assertFalse($order->canInviteTeammates());

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $body = $this->catlabApi->sendEmailCalls[0]['body'];
        $this->assertStringContainsString('Voorbereiding', $body);
        $this->assertStringNotContainsString('Nodig je teamgenoten uit', $body);
        $this->assertStringNotContainsString('/thanks', $body);
    }

    public function testInviteUrlPlaceholderIsEmptyForATeamlessOrder()
    {
        $organisation = $this->createOrganisation();
        $event = $this->createEvent($organisation);
        $category = $this->createTicketCategory($event, 15.0);
        $admin = $this->createUser();
        $admin->admin = true;
        $admin->save();
        $organisation->users()->attach($admin, [ 'role' => Organisation::ROLE_ADMIN ]);
        $this->actingAs($admin)
            ->put('/admin/emails/' . EmailTemplates::CONFIRMATION, [ 'fields' => [
                'subject' => 'Bevestiging',
                'content' => '<p><a href="{{ order.invite_url }}">Eigen link</a></p>'
            ] ])->assertRedirect();
        auth()->logout();

        $this->post("/events/{$event->id}/register", [
            'category' => $category->id,
            'email' => 'guest@example.test',
        ])->assertRedirect();
        $order = Order::query()->firstOrFail();
        $this->catlabApi->orderStatus = 'ACCEPTED';
        $this->get("/orders/{$order->id}/sync?sig=" . $order->syncSignature())->assertStatus(200);

        $this->assertNotEmpty($this->catlabApi->sendEmailCalls);
        $body = $this->catlabApi->sendEmailCalls[0]['body'];
        $this->assertStringContainsString('href="">Eigen link', $body);
        $this->assertStringNotContainsString('/thanks', $body);
    }

    public function testOwnOrganisationTextCanUseTheInviteUrl()
    {
        $order = $this->confirmedTeamOrder();
        $organisation = $order->event->organisation;

        $admin = $this->createUser();
        $admin->admin = true;
        $admin->save();
        $organisation->users()->attach($admin, [ 'role' => Organisation::ROLE_ADMIN ]);
        $this->actingAs($admin)
            ->put('/admin/emails/' . EmailTemplates::CONFIRMATION, [ 'fields' => [
                'subject' => 'Bevestiging',
                'content' => '<p><a href="{{ order.invite_url }}">Eigen link</a> <a href="{{ team.url }}">Teampagina</a></p>'
            ] ])->assertRedirect();

        $this->catlabApi->sendEmailCalls = [];
        $order->state = Order::STATE_PENDING;
        $order->save();
        $this->get("/orders/{$order->id}/sync?sig=" . $order->syncSignature())->assertStatus(200);

        $body = $this->catlabApi->sendEmailCalls[0]['body'];
        $this->assertStringContainsString('href="' . e($order->getInviteUrl()) . '">Eigen link', $body);
        $this->assertStringNotContainsString('dan krijgen zij deze info', $body);
        // Stored texts that use team.url keep working.
        $this->assertStringContainsString(
            'href="' . e(action('GroupController@show', [ $order->group_id ])) . '">Teampagina',
            $body
        );
    }

    public function testPreviewOfTheStarterTextHasNoInvitationLine()
    {
        $organisation = $this->createOrganisation();
        $admin = $this->createUser();
        $admin->admin = true;
        $admin->save();
        $organisation->users()->attach($admin, [ 'role' => Organisation::ROLE_ADMIN ]);
        $templates = app(EmailTemplates::class);

        $body = $this->actingAs($admin)
            ->put('/admin/emails/' . EmailTemplates::CONFIRMATION . '/preview', [ 'fields' => [
                'subject' => 'x',
                'content' => $templates->getDefaultContent(EmailTemplates::CONFIRMATION)
            ] ])
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString('Voorbereiding', $body);
        $this->assertStringNotContainsString('Nodig je teamgenoten uit', $body);
        $this->assertStringNotContainsString('{{', $body);
    }
}
