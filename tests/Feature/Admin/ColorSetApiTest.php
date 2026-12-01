<?php

namespace Tests\Feature\Admin;

use App\Models\Color;
use App\Models\ColorSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ColorSetApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);

        foreach ($permissions as $permission) {
            DB::table('user_permissions')->insert(['user_id' => $user->id, 'permission' => $permission]);
        }

        return $user;
    }

    /**
     * EN: A ready color set is saved with its name and the pieces of each color in one packet, and an edit writes its colors again.
     * AR: تشكيلة الألوان الجاهزة تنحفظ باسمها وعدد قطع كل لون بالباكيت الواحد، والتعديل يكتب ألوانها من جديد.
     */
    public function test_a_set_is_saved_with_the_pieces_of_each_color(): void
    {
        [$black, $brown, $gold] = Color::factory()->count(3)->create()->all();
        $this->actingAs($this->userWith('color_set.view', 'color_set.create', 'color_set.update'));

        $id = $this->postJson('/admin-api/color-sets', [
            'name' => 'Classic 20',
            'colors' => [
                ['color_id' => $black->id, 'pieces' => 8],
                ['color_id' => $brown->id, 'pieces' => 6],
                ['color_id' => $gold->id, 'pieces' => 6],
            ],
        ])->assertCreated()->assertJsonPath('data.pieces', 20)->json('data.id');

        $this->putJson("/admin-api/color-sets/{$id}", [
            'name' => 'Classic 24',
            'colors' => [
                ['color_id' => $black->id, 'pieces' => 14],
                ['color_id' => $gold->id, 'pieces' => 10],
            ],
        ])->assertOk();

        $set = $this->getJson('/admin-api/color-sets')->assertOk()->json('data.0');

        $this->assertSame('Classic 24', $set['name']);
        $this->assertSame(24, $set['pieces']);
        $this->assertSame(
            [[$black->id, 14], [$gold->id, 10]],
            array_map(fn (array $color): array => [$color['color_id'], $color['pieces']], $set['colors']),
        );
    }

    /**
     * EN: A set is refused when its pieces do not make a whole packet (20 or 24), when a color is written twice, and when its name is taken.
     * AR: التشكيلة تنرفض إذا قطعها ما تسوي باكيت كامل (20 أو 24)، وإذا لون مكتوب مرتين، وإذا اسمها مأخوذ.
     */
    public function test_a_set_must_fill_a_packet_with_each_color_once(): void
    {
        [$black, $brown] = Color::factory()->count(2)->create()->all();
        ColorSet::factory()->create(['name' => 'Classic']);
        $this->actingAs($this->userWith('color_set.create'));

        $this->postJson('/admin-api/color-sets', ['name' => 'Short', 'colors' => [
            ['color_id' => $black->id, 'pieces' => 10],
            ['color_id' => $brown->id, 'pieces' => 8],
        ]])->assertJsonValidationErrors('colors');

        $this->postJson('/admin-api/color-sets', ['name' => 'Twice', 'colors' => [
            ['color_id' => $black->id, 'pieces' => 10],
            ['color_id' => $black->id, 'pieces' => 10],
        ]])->assertJsonValidationErrors('colors.1.color_id');

        $this->postJson('/admin-api/color-sets', ['name' => 'Classic', 'colors' => [
            ['color_id' => $black->id, 'pieces' => 10],
            ['color_id' => $brown->id, 'pieces' => 10],
        ]])->assertJsonValidationErrors('name');

        $this->assertSame(1, ColorSet::query()->count());
    }

    /**
     * EN: A purchase line is offered only the sets that fill its packet, each with its colors ready to be written in the line.
     * AR: بند الشراء تطلعله بس التشكيلات اللي تعبّي باكيته، وكل وحدة ويا ألوانها جاهزة تنكتب بالبند.
     */
    public function test_a_purchase_line_is_offered_the_sets_of_its_packet(): void
    {
        $black = Color::factory()->create(['name' => 'Black']);
        $gold = Color::factory()->create(['name' => 'Gold']);
        ColorSet::factory()->withColors([$black->id => 20])->create(['name' => 'Twenty']);
        ColorSet::factory()->withColors([$black->id => 14, $gold->id => 10])->create(['name' => 'Twenty four']);

        $response = $this->actingAs($this->userWith())
            ->getJson('/admin-api/purchase-invoices/color-set-options?pieces=24')
            ->assertOk();

        $this->assertSame(['Twenty four'], array_column($response->json('data'), 'label'));
        $this->assertSame([
            ['color_id' => $black->id, 'color' => 'Black', 'pieces' => 14],
            ['color_id' => $gold->id, 'color' => 'Gold', 'pieces' => 10],
        ], $response->json('data.0.colors'));
    }

    /**
     * EN: A color that is in a ready set cannot be deleted until it is taken out of the set.
     * AR: اللون اللي بتشكيلة جاهزة ما ينحذف إلا بعد ما ينشال من التشكيلة.
     */
    public function test_a_color_in_a_set_is_not_deleted(): void
    {
        $black = Color::factory()->create();
        ColorSet::factory()->withColors([$black->id => 20])->create();
        $this->actingAs($this->userWith('color.delete'));

        $this->deleteJson("/admin-api/colors/{$black->id}")->assertUnprocessable();

        $this->assertNotSoftDeleted($black);
    }

    /**
     * EN: Without the create permission a set cannot be added.
     * AR: بدون صلاحية الإضافة ما تنضاف تشكيلة.
     */
    public function test_create_needs_the_permission(): void
    {
        $this->actingAs($this->userWith('color_set.view'))
            ->postJson('/admin-api/color-sets', ['name' => 'Classic'])
            ->assertForbidden();
    }
}
