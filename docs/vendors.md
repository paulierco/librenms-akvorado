# Vendors with tested LAG names

LAG membership is always read strictly from active LibreNMS `ports_stack` rows (`high_port_id` = member, `low_port_id` = aggregate) and is never invented from interface names. Tested vendor structures:

- **Alcatel-Lucent OmniSwitch AOS6 / AOS8:** `0/N` (`ieee8023adLag`) ← physical `ethernetCsmacd` members (displayed as `LAG N`).
- **Cisco IOS / IOS-XE:** `Po<N>` and `Port-channel<N>` (`propVirtual` / `propMultiplexor`) ← all active `ports_stack` children are `ethernetCsmacd`. Non-LAGs such as `StackPort1`, VLAN interfaces, and subinterfaces (`Po1.400 <- Po1`) remain excluded.
- **HP ProCurve / ArubaOS-Switch:** `Trk<N>` (`propMultiplexor` / `propVirtual`) ← all active `ports_stack` children are `ethernetCsmacd`.
- **Juniper Junos:** `ae<N>` (`ieee8023adLag`) resolved through logical units `ae<N>.<unit>` (`propVirtual`) ← member units (`propVirtual`) ← exactly one `ethernetCsmacd` port each. Displayed as `ae<N>`; combines multiple units, counts each physical member once for SNMP, and matches `ae<N>`, its units, member units, and physical ports in flow filters.
- **Standard IF-MIB `ieee8023adLag` platforms:** Cisco Nexus (`Po<N>`), Cisco IOS-XR (`BE<N>`), Aruba CX (`lag<N>`), Dell OS10 (`Po<N>`), Huawei VRP (`Eth-Trunk<N>`), and FortiGate (`lag_*`).

If a switch exposes no `ports_stack` rows (for example, some AOS7 models) or a member port is missing or unauthorized for the current user, the plugin keeps original port names and does not guess LAG membership.
