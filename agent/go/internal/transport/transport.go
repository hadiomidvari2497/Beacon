// Package transport talks to the Beacon server over HTTP(S).
package transport

import (
	"bytes"
	"context"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"strings"
	"time"

	"beaconagent/internal/model"
)

var (
	// ErrPending means the server knows this device but an operator has not approved it yet.
	ErrPending = errors.New("device is waiting for approval")
	// ErrUnauthorized means the token was rejected (device removed, disabled or token rotated).
	ErrUnauthorized = errors.New("agent token rejected")
	// ErrAlreadyRegistered means this machine is already enrolled on the server.
	ErrAlreadyRegistered = errors.New("machine already registered")
)

// CertError is returned when the server's TLS certificate is not trusted; it carries the
// SHA-256 fingerprint so an administrator can decide to pin it.
type CertError struct {
	Fingerprint string
	Err         error
}

func (e *CertError) Error() string {
	return fmt.Sprintf("server certificate is not trusted (sha256 %s): %v", e.Fingerprint, e.Err)
}
func (e *CertError) Unwrap() error { return e.Err }

// Client is a Beacon API client.
type Client struct {
	Base    string
	Token   string
	Version string
	http    *http.Client
}

// NormalizeServer turns "beacon.example.com" or "10.0.0.5:8443" into a base URL.
// Without a scheme https is assumed.
func NormalizeServer(input string) (string, error) {
	s := strings.TrimSpace(input)
	if s == "" {
		return "", errors.New("server address is empty")
	}
	if !strings.Contains(s, "://") {
		s = "https://" + s
	}
	u, err := url.Parse(s)
	if err != nil || u.Host == "" {
		return "", fmt.Errorf("invalid server address %q", input)
	}
	if u.Scheme != "http" && u.Scheme != "https" {
		return "", errors.New("server address must start with http:// or https://")
	}
	return u.Scheme + "://" + u.Host, nil
}

// New builds a client. A non-empty pin (hex SHA-256 of the leaf certificate) replaces normal
// certificate verification, which allows self-signed servers without disabling checks entirely.
func New(base, token, version, pin string) *Client {
	tlsCfg := &tls.Config{MinVersion: tls.VersionTLS12}
	if pin != "" {
		want := strings.ToLower(strings.ReplaceAll(strings.TrimSpace(pin), ":", ""))
		want = strings.TrimPrefix(want, "sha256") // accept "sha256:ab:cd..." as printed by other tools
		tlsCfg.InsecureSkipVerify = true          //nolint:gosec // replaced by the pin check below
		tlsCfg.VerifyPeerCertificate = func(raw [][]byte, _ [][]*x509.Certificate) error {
			if len(raw) == 0 {
				return errors.New("server sent no certificate")
			}
			sum := sha256.Sum256(raw[0])
			if hex.EncodeToString(sum[:]) != want {
				return errors.New("server certificate does not match the pinned fingerprint")
			}
			return nil
		}
	}
	return &Client{
		Base:    strings.TrimRight(base, "/"),
		Token:   token,
		Version: version,
		http: &http.Client{
			Timeout: 30 * time.Second,
			Transport: &http.Transport{
				TLSClientConfig:       tlsCfg,
				Proxy:                 http.ProxyFromEnvironment,
				DialContext:           (&net.Dialer{Timeout: 10 * time.Second}).DialContext,
				TLSHandshakeTimeout:   10 * time.Second,
				ResponseHeaderTimeout: 25 * time.Second,
				MaxIdleConns:          2,
				IdleConnTimeout:       60 * time.Second,
			},
		},
	}
}

func (c *Client) do(ctx context.Context, method, path string, body any, out any) (int, error) {
	var rd io.Reader
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return 0, err
		}
		rd = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.Base+path, rd)
	if err != nil {
		return 0, err
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "BeaconAgent/"+c.Version)
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	if c.Token != "" {
		req.Header.Set("X-Beacon-Agent-Token", c.Token)
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return 0, c.wrapTLS(err)
	}
	defer resp.Body.Close()
	data, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if out != nil && len(data) > 0 {
		_ = json.Unmarshal(data, out)
	}
	return resp.StatusCode, nil
}

// wrapTLS converts an untrusted-certificate failure into a CertError with the fingerprint.
func (c *Client) wrapTLS(err error) error {
	var unknown x509.UnknownAuthorityError
	var invalid x509.CertificateInvalidError
	var host x509.HostnameError
	if errors.As(err, &unknown) || errors.As(err, &invalid) || errors.As(err, &host) {
		if fp := c.fetchFingerprint(); fp != "" {
			return &CertError{Fingerprint: fp, Err: err}
		}
	}
	return err
}

func (c *Client) fetchFingerprint() string {
	u, err := url.Parse(c.Base)
	if err != nil || u.Scheme != "https" {
		return ""
	}
	host := u.Host
	if !strings.Contains(host, ":") {
		host += ":443"
	}
	conn, err := tls.DialWithDialer(&net.Dialer{Timeout: 8 * time.Second}, "tcp", host,
		&tls.Config{InsecureSkipVerify: true, ServerName: u.Hostname()}) //nolint:gosec // only reads the certificate to show its fingerprint
	if err != nil {
		return ""
	}
	defer conn.Close()
	certs := conn.ConnectionState().PeerCertificates
	if len(certs) == 0 {
		return ""
	}
	sum := sha256.Sum256(certs[0].Raw)
	return hex.EncodeToString(sum[:])
}

// Health checks that the server answers like Beacon.
func (c *Client) Health(ctx context.Context) error {
	var out struct {
		Status string `json:"status"`
	}
	code, err := c.do(ctx, http.MethodGet, "/api/health", nil, &out)
	if err != nil {
		return err
	}
	if code != http.StatusOK {
		return fmt.Errorf("server answered HTTP %d on /api/health — is this the Beacon address?", code)
	}
	return nil
}

// EnrollRequest describes this machine to the server.
type EnrollRequest struct {
	MachineID    string `json:"machine_id"`
	Hostname     string `json:"hostname"`
	Platform     string `json:"platform"`
	OSVersion    string `json:"os_version,omitempty"`
	AgentVersion string `json:"agent_version"`
}

// EnrollResult is the server's answer to a successful enrollment.
type EnrollResult struct {
	DeviceID         int64  `json:"device_id"`
	DeviceUUID       string `json:"device_uuid"`
	AgentToken       string `json:"agent_token"`
	EnrollmentStatus string `json:"enrollment_status"`
}

// Enroll registers the machine and returns the device credentials.
func (c *Client) Enroll(ctx context.Context, req EnrollRequest) (*EnrollResult, error) {
	var out EnrollResult
	var errBody struct {
		Message string `json:"message"`
	}
	code, err := c.postDecode(ctx, "/api/agent/enroll", req, &out, &errBody)
	if err != nil {
		return nil, err
	}
	switch code {
	case http.StatusCreated, http.StatusOK:
		return &out, nil
	case http.StatusConflict:
		return nil, fmt.Errorf("%w: %s", ErrAlreadyRegistered, errBody.Message)
	default:
		if errBody.Message != "" {
			return nil, fmt.Errorf("enrollment failed (HTTP %d): %s", code, errBody.Message)
		}
		return nil, fmt.Errorf("enrollment failed (HTTP %d)", code)
	}
}

func (c *Client) postDecode(ctx context.Context, path string, body, out, errOut any) (int, error) {
	b, _ := json.Marshal(body)
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.Base+path, bytes.NewReader(b))
	if err != nil {
		return 0, err
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("User-Agent", "BeaconAgent/"+c.Version)
	if c.Token != "" {
		req.Header.Set("X-Beacon-Agent-Token", c.Token)
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return 0, c.wrapTLS(err)
	}
	defer resp.Body.Close()
	data, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if resp.StatusCode >= 200 && resp.StatusCode < 300 {
		if out != nil {
			_ = json.Unmarshal(data, out)
		}
	} else if errOut != nil {
		_ = json.Unmarshal(data, errOut)
	}
	return resp.StatusCode, nil
}

// Heartbeat tells the server the agent is alive and returns the enrollment status.
func (c *Client) Heartbeat(ctx context.Context, deviceID int64, health map[string]any) (string, error) {
	var out struct {
		EnrollmentStatus string `json:"enrollment_status"`
	}
	var errOut struct{}
	code, err := c.postDecode(ctx, fmt.Sprintf("/api/devices/%d/heartbeat", deviceID),
		map[string]any{"agent_version": c.Version, "health": health}, &out, &errOut)
	if err != nil {
		return "", err
	}
	switch {
	case code == http.StatusUnauthorized:
		return "", ErrUnauthorized
	case code >= 200 && code < 300:
		return out.EnrollmentStatus, nil
	default:
		return "", fmt.Errorf("heartbeat failed (HTTP %d)", code)
	}
}

// SendEvents uploads a batch. nil means the server stored it.
func (c *Client) SendEvents(ctx context.Context, deviceID int64, events []model.Event) error {
	var errOut struct {
		Status  string              `json:"status"`
		Message string              `json:"message"`
		Errors  map[string][]string `json:"errors"`
	}
	code, err := c.postDecode(ctx, fmt.Sprintf("/api/devices/%d/events", deviceID),
		map[string]any{"events": events}, nil, &errOut)
	if err != nil {
		return err
	}
	switch {
	case code == http.StatusAccepted || code == http.StatusOK:
		return nil
	case code == http.StatusForbidden && errOut.Status == "pending_approval":
		return ErrPending
	case code == http.StatusUnauthorized:
		return ErrUnauthorized
	case code == http.StatusUnprocessableEntity || code == http.StatusRequestEntityTooLarge:
		msg := errOut.Message
		for field, problems := range errOut.Errors {
			if len(problems) > 0 {
				msg = field + ": " + problems[0]
				break
			}
		}
		return &RejectedError{Code: code, Message: msg}
	default:
		return fmt.Errorf("server answered HTTP %d", code)
	}
}

// RejectedError means the server will never accept this exact batch (validation failure).
type RejectedError struct {
	Code    int
	Message string
}

func (e *RejectedError) Error() string {
	return fmt.Sprintf("server rejected the batch (HTTP %d): %s", e.Code, e.Message)
}
