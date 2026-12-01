<?php

namespace Tests\Unit;

use App\Support\AuthorizedHostnames;
use PHPUnit\Framework\TestCase;

final class AuthorizedHostnamesTest extends TestCase
{
    public function test_apex_and_www_authorize_each_other(): void
    {
        $this->assertSame(['snorvideo.com', 'www.snorvideo.com'], AuthorizedHostnames::expand(['snorvideo.com']));
        $this->assertSame(['www.example.com', 'example.com'], AuthorizedHostnames::expand(['https://WWW.Example.com/path']));
    }

    public function test_no_other_host_is_authorized_and_duplicates_collapse(): void
    {
        $this->assertSame(
            ['example.com', 'www.example.com', 'blog.example.com', 'www.blog.example.com'],
            AuthorizedHostnames::expand(['example.com', 'www.example.com', 'blog.example.com', 'example.com.', ''])
        );
        $this->assertSame(['www.co'], AuthorizedHostnames::expand(['www.co']));
        $this->assertNotContains('example.com', AuthorizedHostnames::expand(['blog.example.com']));
    }
}
