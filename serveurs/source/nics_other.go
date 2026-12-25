//go:build !windows

package main

import "net"

func nicInfo() map[string]nic {
	out := map[string]nic{}
	ifs, _ := net.Interfaces()
	for _, i := range ifs {
		if exists("/sys/class/net/" + i.Name + "/wireless") {
			out[i.Name] = nic{kind: kindWifi}
		}
	}
	return out
}
