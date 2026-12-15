# FortiGate traffic logging

Beacon stores every accepted Syslog message as an event, including the original message and raw frame. FortiGate traffic records (\`type=traffic\`) are additionally normalized into \`vendor_data\` for the Log Explorer detail drawer.

## Normalized traffic fields

When present in the FortiGate key/value record, Beacon extracts:

- Source and destination IP addresses and ports
- IP protocol number and service
- Action, policy ID/type, and ingress/egress interfaces
- Sent/received bytes and packets
- Session duration and session ID
- Direction, application/application category, NAT translation, and transport

The original message is preserved unchanged. Fields absent from a particular FortiOS log subtype remain absent; Beacon does not synthesize values. The parser accepts all \`type=traffic\` subtypes, including forward and local traffic records.

## FortiGate configuration requirements

Syslog forwarding and traffic-log generation are separate controls:

1. Enable forwarding of forward-traffic in the Syslog filter.
2. On each firewall policy whose sessions should be logged, set its traffic logging to **All Sessions** (\`logtraffic all\`). The UTM-only option does not record every accepted session.
3. Apply this only to the policies you intend to monitor. All-session logging can create substantial Syslog volume, Redis queue load, database writes, and disk usage.
4. In a multi-VDOM setup, verify the policy logging setting in the VDOM that owns the policy. Global Syslog destination settings do not automatically enable per-policy session logging.

Example policy-level CLI (replace the placeholder with the intended policy ID and execute in the correct VDOM):

\`\`\`text
config firewall policy
    edit <policy-id>
        set logtraffic all
    next
end
\`\`\`

Do not enable this indiscriminately on every policy without considering event volume and retention.

## Verification

Generate a test connection that matches the policy, then confirm:

- The FortiGate emits a \`type=traffic\` record for that session.
- Beacon's Syslog intake UDP/TCP counter increases.
- The event appears in Log Explorer with \`fw_log\` (accepted) or \`fw_drop\` (denied).
- Opening the event shows the available normalized FortiGate fields and the original message.

A Syslog parser cannot recover sessions that FortiGate did not generate or forward. It also does not collect packet payloads or provide packet capture.
