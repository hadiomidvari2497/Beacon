// Package model defines the event shape shared by every collector and sent to Beacon.
package model

import "time"

// Syslog-style severities, matching what the Beacon panel expects (0 = emergency … 7 = debug).
const (
	SevCritical = 2
	SevError    = 3
	SevWarning  = 4
	SevNotice   = 5
	SevInfo     = 6
	SevDebug    = 7
)

// Event is one thing that happened on the machine.
type Event struct {
	OccurredAt time.Time      `json:"occurred_at"`
	Severity   int            `json:"severity"`
	Category   string         `json:"category"`
	Message    string         `json:"message"`
	Data       map[string]any `json:"data,omitempty"`
}

// Sink receives events from collectors. It must never block for long.
type Sink func(Event)
