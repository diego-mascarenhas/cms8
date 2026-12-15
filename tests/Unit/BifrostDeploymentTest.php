<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class BifrostDeploymentTest extends TestCase
{
    private const DIRECTORY = __DIR__.'/../../deploy/bifrost';

    private function runBash(string $commands, string $input = ''): Process
    {
        $process = new Process(['bash', '-c', "source ./install.sh\n".$commands], self::DIRECTORY);
        $process->setInput($input);
        $process->mustRun();

        return $process;
    }

    public function test_settings_are_data_and_reject_invalid_or_ambiguous_hosts(): void
    {
        $settings = file_get_contents(self::DIRECTORY.'/config.example');
        $this->runBash('load_config /dev/stdin', $settings);
        foreach ([
            $settings."\nRTC_HOST=other.example.org",
            $settings."\nUNEXPECTED=value",
            $settings."\nEXTRA=\$(echo unexpected)",
            str_replace('49.12.217.97', '256.0.0.1', $settings),
            str_replace('turn.idoneo.dev', 'rtc.idoneo.dev', $settings),
            str_replace('2466407', '2466399', $settings),
            str_replace('LIVEKIT_SHA256=', '#', $settings),
        ] as $invalid)
        {
            $result = $this->runBash('if (load_config /dev/stdin); then exit 1; fi', $invalid);
            $this->assertStringContainsString('ERROR:', $result->getErrorOutput());
        }
    }

    public function test_only_a_matching_forge_certificate_pair_is_accepted(): void
    {
        $path = '/etc/nginx/ssl/domains/42/123/server';
        $pair = "ssl_certificate {$path}.crt;\nssl_certificate_key {$path}.key;\n";
        $result = $this->runBash(<<<'BASH'
            file=$(mktemp)
            trap 'rm -f -- "$file"' EXIT
            cat > "$file"
            forge_certificate "$file" 42
            if (forge_certificate "$file" 43); then exit 1; fi
            echo 'ssl_certificate_key /other.key;' >> "$file"
            if (forge_certificate "$file" 42); then exit 1; fi
            BASH, $pair);
        $this->assertSame($path.'.crt', trim($result->getOutput()));
    }

    public function test_installation_requires_an_explicit_mode_and_one_matching_forge_include(): void
    {
        $process = $this->runBash(<<<'BASH'
            if (run_install); then exit 1; fi
            if (sync_tls --install); then exit 1; fi
            if (render_main /dev/null /http /stream); then exit 1; fi
            if (render_main /dev/stdin /http /stream); then exit 1; fi
            BASH, str_repeat("include /etc/nginx/sites-enabled/*;\n", 2));
        $this->assertSame(2, substr_count($process->getErrorOutput(), 'Usage:'));
        $this->assertSame(2, substr_count($process->getErrorOutput(), 'exactly one'));
    }

    public function test_recordings_setup_does_not_reinstall_or_reload_bifrost(): void
    {
        $process = $this->runBash(<<<'BASH'
            if (prepare_recordings livekit); then exit 1; fi
            if (prepare_recordings root); then exit 1; fi
            if (prepare_recordings ../invalid); then exit 1; fi
            load_config() { echo config; }
            lock_host() { echo lock; }
            prepare_recordings() { echo "directory $1"; }
            run_install --prepare-recordings bifrost-media
            BASH);
        $this->assertSame("config\nlock\ndirectory bifrost-media\n", $process->getOutput());
        $this->assertSame(3, substr_count($process->getErrorOutput(), 'ERROR:'));
    }

    public function test_only_stream_owns_443_and_each_domain_has_its_own_backend(): void
    {
        $process = $this->runBash(<<<'BASH'
            load_config config.example
            work=$(mktemp -d)
            trap 'rm -rf -- "$work"' EXIT
            certs=(/rtc/server.crt /turn/server.crt)
            expected=(rtc-fingerprint turn-fingerprint)
            render_files
            render_main /dev/stdin /http /stream
            cat "$work/http" "$work/stream" "$work/livekit.yaml" "$work/$name.service" "$work/$name.timer"
            BASH, "http {\n    include /etc/nginx/sites-enabled/*;\n}\n");
        $output = $process->getOutput();
        $this->assertStringContainsString("http {\n    include /http;\n}\ninclude /stream;", $output);
        $this->assertStringNotContainsString('sites-enabled', $output);
        $this->assertStringNotContainsString('letsencrypt', $output);
        $this->assertSame(3, substr_count($output, 'listen 443 ssl'));
        $this->assertStringContainsString('ssl_reject_handshake on;', $output);
        $this->assertMatchesRegularExpression('~server_name rtc\.idoneo\.dev;[^}]*ssl_certificate /rtc/server.crt;[^}]*127.0.0.1:8088;~', $output);
        $this->assertMatchesRegularExpression('~server_name turn\.idoneo\.dev;[^}]*ssl_certificate /turn/server.crt;[^}]*127.0.0.1:5349;~', $output);
        $this->assertStringContainsString('proxy_pass http://127.0.0.1:7880;', $output);
        $this->assertStringContainsString('proxy_set_header Upgrade $http_upgrade;', $output);
        $this->assertStringContainsString('external_tls: true', $output);
        $this->assertStringContainsString('bifrost-forge-tls --sync', $output);
        $this->assertStringContainsString('OnUnitInactiveSec=15min', $output);
    }

    public function test_sync_skips_unchanged_certificates_and_restores_the_file_on_failure(): void
    {
        $result = $this->runBash(<<<'BASH'
            root=$(mktemp -d)
            trap 'rm -rf -- "$root"' EXIT
            settings=config.example
            stream=$root/stream
            lock_host() { :; }
            read_certificates() { certs=(/rtc/server.crt /turn/server.crt); expected=("$version" second); }
            verify_live() { return 0; }
            nginx() { :; }
            systemctl() { :; }
            reload_and_verify() { echo reload; [[ $version != broken ]] || exit 1; }
            load_config "$settings"
            version=initial
            read_certificates
            render_stream > "$stream"
            (sync_tls --sync)
            version=renewed
            if (sync_tls --check); then exit 1; fi
            grep -q initial "$stream"
            (sync_tls --sync)
            grep -q renewed "$stream"
            version=broken
            if (sync_tls --sync); then exit 1; fi
            grep -q renewed "$stream"
            BASH);
        $this->assertSame(2, substr_count($result->getOutput(), 'reload'));
        $this->assertStringContainsString('Forge certificates changed', $result->getErrorOutput());
    }
}
