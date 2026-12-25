package main

import (
	"net"
	"unsafe"

	"golang.org/x/sys/windows"
)

// nicInfo : le type de chaque carte, donné par Windows (sûr même si la carte a été renommée).
func nicInfo() map[string]nic {
	out := map[string]nic{}
	size := uint32(15000)
	flags := uint32(windows.GAA_FLAG_INCLUDE_GATEWAYS | windows.GAA_FLAG_SKIP_ANYCAST | windows.GAA_FLAG_SKIP_MULTICAST | windows.GAA_FLAG_SKIP_DNS_SERVER)
	var buf []byte
	done := false
	for range 4 {
		buf = make([]byte, size)
		err := windows.GetAdaptersAddresses(windows.AF_UNSPEC, flags, 0, (*windows.IpAdapterAddresses)(unsafe.Pointer(&buf[0])), &size)
		if err == nil {
			done = true
			break
		}
		if err != windows.ERROR_BUFFER_OVERFLOW {
			flags = 0 // sans les passerelles, le type des cartes suffit
		}
	}
	if !done {
		return out
	}
	for p := (*windows.IpAdapterAddresses)(unsafe.Pointer(&buf[0])); p != nil; p = p.Next {
		var n nic
		switch p.IfType {
		case windows.IF_TYPE_IEEE80211:
			n.kind = kindWifi
		case windows.IF_TYPE_ETHERNET_CSMACD:
			n.kind = kindCable
		case windows.IF_TYPE_PPP, windows.IF_TYPE_TUNNEL:
			n.kind = kindOther
		}
		d := windows.UTF16PtrToString(p.Description)
		if n.kind == kindCable && wifiNIC(d) {
			n.kind = kindWifi
		}
		if virtualNIC(d) {
			n.kind = kindOther
		}
		for g := p.FirstGatewayAddress; g != nil && n.gw == ""; g = g.Next {
			if ip := g.Address.IP(); ip != nil && ip.To4() != nil && !ip.Equal(net.IPv4zero) {
				n.gw = ip.String()
			}
		}
		out[windows.UTF16PtrToString(p.FriendlyName)] = n
	}
	return out
}
