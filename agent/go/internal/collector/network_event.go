package collector

import (
	"fmt"
	"strings"
	"time"

	"beaconagent/internal/model"
	"beaconagent/internal/netmon"
)

// NetworkEvent describes a newly seen connection. image and user may be empty.
func NetworkEvent(o netmon.Observation, now time.Time, image, user string) model.Event {
	r := o.Row
	if image == "" {
		image = "pid " + fmt.Sprint(r.PID)
	}
	exe := image
	if i := strings.LastIndexAny(image, `\/`); i >= 0 {
		exe = image[i+1:]
	}
	svcPort := o.ServicePort()
	svc := netmon.ServiceName(svcPort)
	label := fmt.Sprint(svcPort)
	if svc != "" {
		label = fmt.Sprintf("%d/%s", svcPort, svc)
	}
	sev := model.SevInfo
	if netmon.Sensitive(svcPort) {
		sev = model.SevNotice
	}
	data := map[string]any{
		"pid": r.PID, "image": image, "user": user, "actor": user, "port": int(svcPort), "service": svc,
		"local_ip": r.LocalIP.String(), "local_port": r.LocalPort,
	}
	var msg string
	switch o.Kind {
	case "in":
		data["activity"], data["peer_ip"], data["peer_port"] = "net_in", r.RemoteIP.String(), r.RemotePort
		msg = fmt.Sprintf("Inbound connection: %s:%d → this PC port %s (%s)", r.RemoteIP, r.RemotePort, label, exe)
	case "listen":
		data["activity"], data["port"] = "net_listen", int(r.LocalPort)
		delete(data, "service")
		label = fmt.Sprint(r.LocalPort)
		if n := netmon.ServiceName(r.LocalPort); n != "" {
			label += "/" + n
		}
		msg = fmt.Sprintf("New listening port: %s on %s (%s)", label, r.LocalIP, exe)
		sev = model.SevNotice
	default:
		data["activity"], data["peer_ip"] = "net_out", r.RemoteIP.String()
		msg = fmt.Sprintf("Outbound connection: %s → %s:%s (%s)", exe, r.RemoteIP, label, user)
	}
	return model.Event{OccurredAt: now, Severity: sev, Category: "network", Message: msg, Data: data}
}
