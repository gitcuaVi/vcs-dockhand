<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * Kiểm tra sức khỏe ứng dụng (dùng cho healthcheck container).
     */
    public function test_the_application_health_endpoint_responds(): void
    {
        $this->get('/up')->assertStatus(200);
    }
}
