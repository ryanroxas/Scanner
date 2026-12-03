<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The root path redirects to the admin scans list.
     */
    public function test_the_root_redirects_to_scans(): void
    {
        $this->get('/')->assertRedirect('/scans');
    }
}
