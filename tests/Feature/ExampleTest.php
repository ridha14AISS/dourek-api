<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /** الجذر يرد بتعريف قصير (الخادم واجهة API فقط) */
    public function test_root_answers_with_a_short_json_identity(): void
    {
        $this->getJson('/')->assertOk()->assertJson(['name' => 'dourek-api', 'status' => 'ok']);
    }
}
