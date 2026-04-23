--TEST--
get_loaded_remote_configs, get_agent_info, get_agent_sampling_config return correct content
--SKIPIF--
<?php include __DIR__ . '/includes/skipif_no_dev_env.inc'; ?>
<?php if (getenv('USE_ZEND_ALLOC') === '0' && !getenv('SKIP_ASAN')) die('skip: valgrind is too slow for timing-sensitive RC polling'); ?>
--ENV--
DD_AGENT_HOST=request-replayer
DD_TRACE_AGENT_PORT=80
DD_TRACE_AGENT_FLUSH_INTERVAL=333
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_INSTRUMENTATION_TELEMETRY_ENABLED=0
DD_REMOTE_CONFIG_POLL_INTERVAL_SECONDS=0.01
DD_TRACE_SIDECAR_TRACE_SENDER=1
DD_DYNAMIC_INSTRUMENTATION_ENABLED=1
--INI--
datadog.service=shm_data_test
datadog.env=test
datadog.trace.agent_test_session_token=remote-config/shm_data_internal_fns
--FILE--
<?php

require __DIR__ . '/remote_config/remote_config.inc';
include __DIR__ . '/includes/request_replayer.inc';

reset_request_replayer();
$rr = new RequestReplayer();

// Feed a known /info payload to the request replayer.
file_get_contents('http://request-replayer/set-agent-info', false, stream_context_create([
    'http' => [
        'method'  => 'PUT',
        'header'  => ['Content-Type: application/json',
                      'X-Datadog-Test-Session-Token: remote-config/shm_data_internal_fns'],
        'content' => json_encode([
            'version'         => '7.99.0-test',
            'client_drop_p0s' => true,
            'peer_tags'       => ['db.instance'],
        ]),
    ],
]));

// Block until the sidecar has fetched /info and applied it.
dd_trace_internal_fn('await_agent_info');
$info = dd_trace_internal_fn('get_agent_info');
var_dump(is_array($info));
var_dump($info['version']         ?? 'missing');
var_dump($info['client_drop_p0s'] ?? false);
var_dump(in_array('db.instance', $info['peer_tags'] ?? []));

// Ask the request replayer to reply with sampling rates to the next trace upload.
$rr->setResponse(['rate_by_service' => [
    'service:,env:'                  => 0.5,
    'service:shm_data_test,env:test' => 1.0,
]]);

// Flush a span so the sidecar sends a trace and receives the sampling response.
\DDTrace\start_span();
\DDTrace\close_span();
$rr->waitForDataAndReplay();

// Poll until the sidecar has written the sampling config to SHM.
for ($i = 0; $i < 50; $i++) {
    $sampling = dd_trace_internal_fn('get_agent_sampling_config');
    if (!empty($sampling)) {
        break;
    }
    usleep(100000);
}
var_dump(is_array($sampling));
var_dump(isset($sampling['rate_by_service']));
var_dump((float)($sampling['rate_by_service']['service:shm_data_test,env:test'] ?? -1));

$apmPath  = put_dynamic_config_file(["log_injection_enabled" => true]);
$probeId  = "log1a2b3c4d-0000-0000-0000-000000000001";
put_rc_file(
    "datadog/2/LIVE_DEBUGGING/logProbe_{$probeId}/config",
    json_encode([
        "id"             => $probeId,
        "version"        => 0,
        "type"           => "LOG_PROBE",
        "language"       => "php",
        "where"          => ["typeName" => "Foo", "methodName" => "bar"],
        "segments"       => [],
        "captureSnapshot" => false,
    ])
);

\DDTrace\start_span(); // keep the request alive for VM interrupt

$apmFound = $probeFound = false;
for ($i = 0; $i < 40 && !($apmFound && $probeFound); $i++) {
    $loaded = dd_trace_internal_fn('get_loaded_remote_configs');
    foreach ($loaded as $configId => $_) {
        if (strpos($configId, 'APM_TRACING') !== false) { $apmFound   = true; }
        if (strpos($configId, $probeId)      !== false) { $probeFound = true; }
    }
    if (!$apmFound || !$probeFound) { usleep(250000); }
}

var_dump($apmFound   ? 'APM_TRACING found' : 'APM_TRACING NOT found');
var_dump($probeFound ? 'probe found'       : 'probe NOT found');

foreach ($loaded as $configId => $entry) {
    if (strpos($configId, 'APM_TRACING') !== false) { var_dump($entry['type']); break; }
}
foreach ($loaded as $configId => $entry) {
    if (strpos($configId, $probeId) !== false) {
        var_dump($entry['type']);
        var_dump($entry['id'] === $probeId);
        break;
    }
}

del_rc_file($apmPath);
del_rc_file("datadog/2/LIVE_DEBUGGING/logProbe_{$probeId}/config");

?>
--CLEAN--
<?php
require __DIR__ . '/remote_config/remote_config.inc';
reset_request_replayer();
?>
--EXPECT--
bool(true)
string(11) "7.99.0-test"
bool(true)
bool(true)
bool(true)
bool(true)
float(1)
string(17) "APM_TRACING found"
string(11) "probe found"
string(11) "apm_tracing"
string(5) "probe"
bool(true)
