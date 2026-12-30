#!/usr/bin/env python3
"""
Deterministic sFlow v5 UDP sender for real Akvorado + LibreNMS E2E tests.

Sends real sFlow v5 datagrams (RFC 3176 / sFlow.org v5) with fixed IPv4/TCP/UDP
packet headers, fixed L3/L2 packet sizes, and fixed sampling rates so expected
totals are known in advance without using Akvorado's demo exporter.

Simulates three switches (RFC 5737 documentation IPs only):
  S1 (192.0.2.11) "ingress only": one record per packet, InIf and OutIf known.
  S2 (192.0.2.12) "double records" (OmniSwitch AOS 8 style):
      entering record (InIf known, OutIf = port or LAG 0/4) +
      leaving record  (InIf = 0 -> InIfName = "", OutIf = physical port).
  S3 (192.0.2.13) "LAG": traffic on both physical members (1/1/23, 2/1/23)
      and on the LAG name itself (0/4).
"""

from __future__ import annotations

import argparse
import json
import socket
import struct
import sys
import time
from typing import Any


SAMPLING_RATE = 10_000
L3_BYTES_PER_PACKET = 1462  # IPv4 Total Length -> Akvorado l2bytes = 1462 + 38 = 1500
L2_OVERHEAD_BYTES = 38      # Akvorado console/clickhouse.go: Ethernet(14)+FCS(4)+Preamble/SFD(8)+IPG(12)
L2_BYTES_PER_PACKET = L3_BYTES_PER_PACKET + L2_OVERHEAD_BYTES  # 1500
SAMPLES_PER_DATAGRAM = 6    # Keeps each UDP datagram ~700 bytes (well under 1500 MTU)


def ipv4_checksum(header: bytes) -> int:
    total = 0
    for i in range(0, len(header), 2):
        total += (header[i] << 8) + header[i + 1]
    while total >> 16:
        total = (total & 0xFFFF) + (total >> 16)
    return (~total) & 0xFFFF


def build_raw_eth_ipv4_packet(
    src_ip: str,
    dst_ip: str,
    proto: int,
    src_port: int,
    dst_port: int,
    l3_length: int = L3_BYTES_PER_PACKET,
    src_mac: bytes = b"\x02\x00\x5e\x10\x00\x01",
    dst_mac: bytes = b"\x02\x00\x5e\x20\x00\x02",
) -> bytes:
    eth = dst_mac + src_mac + struct.pack("!H", 0x0800)
    src_b = socket.inet_aton(src_ip)
    dst_b = socket.inet_aton(dst_ip)
    ip_no_csum = struct.pack(
        "!BBHHHBBH4s4s",
        0x45,        # IPv4, IHL=5 (20 bytes)
        0x00,        # DSCP/ECN
        l3_length,   # Total Length (L3 bytes read by Akvorado ParseIPv4)
        0x1234,      # Identification
        0x4000,      # Don't Fragment, offset 0
        64,          # TTL
        proto,       # 6=TCP, 17=UDP
        0,           # Checksum placeholder
        src_b,
        dst_b,
    )
    csum = ipv4_checksum(ip_no_csum)
    ip_hdr = ip_no_csum[:10] + struct.pack("!H", csum) + ip_no_csum[12:]

    if proto == 6:  # TCP (20 bytes, ACK flag set)
        l4_hdr = struct.pack(
            "!HHIIBBHHH",
            src_port,
            dst_port,
            1000,        # seq
            2000,        # ack
            0x50,        # data offset = 5 (20 bytes)
            0x10,        # ACK
            65535,       # window
            0,           # checksum
            0,           # urgent ptr
        )
    else:  # UDP (8 bytes)
        udp_len = max(8, l3_length - 20)
        l4_hdr = struct.pack("!HHHH", src_port, dst_port, udp_len, 0)

    return eth + ip_hdr + l4_hdr


def build_flow_sample(
    seq: int,
    in_if: int,
    out_if: int,
    raw_header: bytes,
    sampling_rate: int = SAMPLING_RATE,
    frame_length: int = L3_BYTES_PER_PACKET + 18,
) -> bytes:
    pad_len = (-len(raw_header)) % 4
    padded = raw_header + (b"\x00" * pad_len)

    # Flow Record: Enterprise=0, Format=1 (Raw Packet Header)
    record_body = struct.pack(
        "!IIII",
        1,                # header_protocol = 1 (Ethernet ISO 802.3)
        frame_length,     # frame_length (incl. FCS)
        4,                # stripped (FCS)
        len(raw_header),  # original header_size
    ) + padded
    record = struct.pack("!II", 1, len(record_body)) + record_body

    use_expanded = (in_if > 0x3FFFFFFF) or (out_if > 0x3FFFFFFF)
    if not use_expanded:
        # Compact Flow Sample: Enterprise=0, Format=1
        source_id = in_if & 0x00FFFFFF
        sample_body = (
            struct.pack(
                "!IIIIIIII",
                seq,
                source_id,
                sampling_rate,
                seq * sampling_rate,
                0,       # drops
                in_if,   # input (0 -> InIf=0 -> InIfName="")
                out_if,  # output
                1,       # num_records
            )
            + record
        )
        return struct.pack("!II", 1, len(sample_body)) + sample_body

    # Expanded Flow Sample: Enterprise=0, Format=3
    sample_body = (
        struct.pack(
            "!IIIIIIIIIII",
            seq,
            0,       # source_id_type = ifIndex
            in_if,   # source_id_index
            sampling_rate,
            seq * sampling_rate,
            0,       # drops
            0,       # input_if_format = ifIndex
            in_if,   # input_if_value
            0,       # output_if_format = ifIndex
            out_if,  # output_if_value
            1,       # num_records
        )
        + record
    )
    return struct.pack("!II", 3, len(sample_body)) + sample_body


def build_sflow_datagram(
    agent_ip: str,
    datagram_seq: int,
    uptime_ms: int,
    samples: list[bytes],
) -> bytes:
    header = struct.pack(
        "!II4sIIII",
        5,                          # sFlow version 5
        1,                          # agent address type = IPv4
        socket.inet_aton(agent_ip), # ExporterAddress in Akvorado
        0,                          # sub_agent_id
        datagram_seq,
        uptime_ms,
        len(samples),
    )
    return header + b"".join(samples)


def traffic_plan() -> list[dict[str, Any]]:
    """
    Fixed traffic streams across S1, S2, and S3.
    Each stream specifies exact sample count; 600 samples * 10,000 * 1,500 L2B = 9,000,000,000 L2B
    = exact 20.0 Mbps average over a 60-minute (3600s) window (above DoubleCountingCheckService's
    10 Mbps threshold per port).
    """
    return [
        # S1 (192.0.2.11): ingress-only, 1 record per packet, 3 busy ports @ 20 Mbps 60m L2 avg each = 60 Mbps total
        {
            "switch": "S1", "exporter": "192.0.2.11", "kind": "entering",
            "in_if": 104, "in_name": "1/1/4", "out_if": 101, "out_name": "1/1/1",
            "src_ip": "198.51.100.11", "dst_ip": "203.0.113.11", "proto": 6, "src_port": 41001, "dst_port": 8443,
            "samples": 600,
        },
        {
            "switch": "S1", "exporter": "192.0.2.11", "kind": "entering",
            "in_if": 104, "in_name": "1/1/4", "out_if": 102, "out_name": "1/1/2",
            "src_ip": "198.51.100.11", "dst_ip": "203.0.113.21", "proto": 6, "src_port": 41002, "dst_port": 8443,
            "samples": 600,
        },
        {
            "switch": "S1", "exporter": "192.0.2.11", "kind": "entering",
            "in_if": 104, "in_name": "1/1/4", "out_if": 103, "out_name": "1/1/3",
            "src_ip": "198.51.100.11", "dst_ip": "203.0.113.31", "proto": 6, "src_port": 41003, "dst_port": 8443,
            "samples": 600,
        },

        # S2 (192.0.2.12): OmniSwitch AOS 8 style double records (entering + leaving with Input=0)
        # Port 1/1/1 (20 Mbps real -> 40 Mbps in All records)
        {
            "switch": "S2", "exporter": "192.0.2.12", "kind": "entering",
            "in_if": 205, "in_name": "1/1/5", "out_if": 201, "out_name": "1/1/1",
            "src_ip": "198.51.100.12", "dst_ip": "203.0.113.12", "proto": 6, "src_port": 42001, "dst_port": 9443,
            "samples": 600,
        },
        {
            "switch": "S2", "exporter": "192.0.2.12", "kind": "leaving",
            "in_if": 0, "in_name": "", "out_if": 201, "out_name": "1/1/1",
            "src_ip": "198.51.100.12", "dst_ip": "203.0.113.12", "proto": 6, "src_port": 42001, "dst_port": 9443,
            "samples": 600,
        },
        # Port 1/1/2 (20 Mbps real)
        {
            "switch": "S2", "exporter": "192.0.2.12", "kind": "entering",
            "in_if": 205, "in_name": "1/1/5", "out_if": 202, "out_name": "1/1/2",
            "src_ip": "198.51.100.12", "dst_ip": "203.0.113.22", "proto": 6, "src_port": 42002, "dst_port": 9443,
            "samples": 600,
        },
        {
            "switch": "S2", "exporter": "192.0.2.12", "kind": "leaving",
            "in_if": 0, "in_name": "", "out_if": 202, "out_name": "1/1/2",
            "src_ip": "198.51.100.12", "dst_ip": "203.0.113.22", "proto": 6, "src_port": 42002, "dst_port": 9443,
            "samples": 600,
        },
        # Port 1/1/3 (20 Mbps real)
        {
            "switch": "S2", "exporter": "192.0.2.12", "kind": "entering",
            "in_if": 205, "in_name": "1/1/5", "out_if": 203, "out_name": "1/1/3",
            "src_ip": "198.51.100.12", "dst_ip": "203.0.113.32", "proto": 6, "src_port": 42003, "dst_port": 9443,
            "samples": 600,
        },
        {
            "switch": "S2", "exporter": "192.0.2.12", "kind": "leaving",
            "in_if": 0, "in_name": "", "out_if": 203, "out_name": "1/1/3",
            "src_ip": "198.51.100.12", "dst_ip": "203.0.113.32", "proto": 6, "src_port": 42003, "dst_port": 9443,
            "samples": 600,
        },
        # LAG 0/4 on S2 (20 Mbps real: entering names LAG 0/4, leaving names physical 1/1/23 + 2/1/23)
        {
            "switch": "S2", "exporter": "192.0.2.12", "kind": "entering",
            "in_if": 205, "in_name": "1/1/5", "out_if": 40000004, "out_name": "0/4",
            "src_ip": "198.51.100.12", "dst_ip": "203.0.113.42", "proto": 6, "src_port": 42004, "dst_port": 9443,
            "samples": 600,
        },
        {
            "switch": "S2", "exporter": "192.0.2.12", "kind": "leaving",
            "in_if": 0, "in_name": "", "out_if": 223, "out_name": "1/1/23",
            "src_ip": "198.51.100.12", "dst_ip": "203.0.113.42", "proto": 6, "src_port": 42004, "dst_port": 9443,
            "samples": 300,
        },
        {
            "switch": "S2", "exporter": "192.0.2.12", "kind": "leaving",
            "in_if": 0, "in_name": "", "out_if": 224, "out_name": "2/1/23",
            "src_ip": "198.51.100.12", "dst_ip": "203.0.113.42", "proto": 6, "src_port": 42004, "dst_port": 9443,
            "samples": 300,
        },

        # S3 (192.0.2.13): LAG switch with traffic on member 1/1/23, member 2/1/23, AND LAG 0/4 itself
        {
            "switch": "S3", "exporter": "192.0.2.13", "kind": "entering",
            "in_if": 301, "in_name": "1/1/1", "out_if": 323, "out_name": "1/1/23",
            "src_ip": "198.51.100.13", "dst_ip": "203.0.113.13", "proto": 17, "src_port": 43001, "dst_port": 51820,
            "samples": 300,
        },
        {
            "switch": "S3", "exporter": "192.0.2.13", "kind": "entering",
            "in_if": 301, "in_name": "1/1/1", "out_if": 324, "out_name": "2/1/23",
            "src_ip": "198.51.100.13", "dst_ip": "203.0.113.13", "proto": 17, "src_port": 43002, "dst_port": 51820,
            "samples": 300,
        },
        {
            "switch": "S3", "exporter": "192.0.2.13", "kind": "entering",
            "in_if": 301, "in_name": "1/1/1", "out_if": 40000004, "out_name": "0/4",
            "src_ip": "198.51.100.13", "dst_ip": "203.0.113.13", "proto": 17, "src_port": 43003, "dst_port": 51820,
            "samples": 300,
        },

        # S4 (192.0.2.14): steady-traffic 1-minute template (10 samples/min/port * 10,000 * 1,500 L2B = 150 MB/min = 20.0 Mbps L2 per port = 60.0 Mbps L2 / 58.48 Mbps L3 total)
        {
            "switch": "S4", "exporter": "192.0.2.14", "kind": "entering",
            "in_if": 404, "in_name": "1/1/4", "out_if": 401, "out_name": "1/1/1",
            "src_ip": "198.51.100.14", "dst_ip": "203.0.113.14", "proto": 6, "src_port": 44001, "dst_port": 443,
            "samples": 10,
        },
        {
            "switch": "S4", "exporter": "192.0.2.14", "kind": "entering",
            "in_if": 404, "in_name": "1/1/4", "out_if": 402, "out_name": "1/1/2",
            "src_ip": "198.51.100.14", "dst_ip": "203.0.113.24", "proto": 6, "src_port": 44002, "dst_port": 443,
            "samples": 10,
        },
        {
            "switch": "S4", "exporter": "192.0.2.14", "kind": "entering",
            "in_if": 404, "in_name": "1/1/4", "out_if": 403, "out_name": "1/1/3",
            "src_ip": "198.51.100.14", "dst_ip": "203.0.113.34", "proto": 6, "src_port": 44003, "dst_port": 443,
            "samples": 10,
        },
    ]


def fleet_template_plan() -> list[dict[str, Any]]:
    """
    One-packet entering & leaving sFlow v5 template records for fleet exporter 203.0.113.101
    across ports 1/1/1, 1/1/2, 1/1/3 so Akvorado's real inlet/outlet pipeline ingests valid
    metadata-enriched rows before ClickHouse expands the 120-exporter fleet history.
    Each sample = 1 packet * 10,000 sampling * 1,500 L2B = 15,000,000 L2B.
    """
    rows: list[dict[str, Any]] = []
    for idx, (out_if, out_name, dst_last) in enumerate([(101, "1/1/1", 1), (102, "1/1/2", 2), (103, "1/1/3", 3)], start=1):
        rows.append({
            "switch": "FLEET_TPL", "exporter": "203.0.113.101", "kind": "entering",
            "in_if": 104, "in_name": "1/1/4", "out_if": out_if, "out_name": out_name,
            "src_ip": "198.51.100.90", "dst_ip": f"198.51.100.{90 + dst_last}", "proto": 6, "src_port": 45000 + idx, "dst_port": 443,
            "samples": 1,
        })
        rows.append({
            "switch": "FLEET_TPL", "exporter": "203.0.113.101", "kind": "leaving",
            "in_if": 0, "in_name": "", "out_if": out_if, "out_name": out_name,
            "src_ip": "198.51.100.90", "dst_ip": f"198.51.100.{90 + dst_last}", "proto": 6, "src_port": 45100 + idx, "dst_port": 443,
            "samples": 1,
        })
    return rows


def main() -> int:
    parser = argparse.ArgumentParser(description="Send deterministic sFlow v5 packets to Akvorado inlet")
    parser.add_argument("--host", default="127.0.0.1", help="Target host (default: 127.0.0.1)")
    parser.add_argument("--port", type=int, default=16343, help="Target UDP port (default: 16343)")
    parser.add_argument("--manifest", required=False, default="", help="Output JSON manifest path")
    parser.add_argument("--delay-ms", type=float, default=3.0, help="Delay between UDP datagrams in ms")
    parser.add_argument("--mode", choices=["main", "fleet-template"], default="main", help="Traffic profile to send")
    args = parser.parse_args()

    streams = fleet_template_plan() if args.mode == "fleet-template" else traffic_plan()
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)

    # Align send start to a clean second so fixed window bounds are deterministic.
    start_ts = int(time.time())
    t0 = time.monotonic()
    dgram_seq: dict[str, int] = {}
    sample_seq: dict[str, int] = {}
    total_datagrams = 0
    total_samples = 0

    summary: dict[str, dict[str, int]] = {}

    # Build per-stream datagram queues and interleave across all switches/streams so every
    # switch spans multiple distinct TimeReceived seconds (Akvorado v2.0.0 Sankey divides by
    # MAX(TimeReceived) - MIN(TimeReceived), which divides by zero if all flows land in 1 second).
    stream_jobs: list[dict[str, Any]] = []
    for st in streams:
        exporter = st["exporter"]
        sw = st["switch"]
        kind = st["kind"]
        n_samples = int(st["samples"])
        raw_hdr = build_raw_eth_ipv4_packet(
            st["src_ip"], st["dst_ip"], st["proto"], st["src_port"], st["dst_port"]
        )

        dgram_seq.setdefault(exporter, 0)
        sample_seq.setdefault(exporter, 0)
        sw_sum = summary.setdefault(
            sw,
            {
                "all_samples": 0, "entering_samples": 0, "leaving_samples": 0,
                "all_l3_bytes": 0, "entering_l3_bytes": 0, "leaving_l3_bytes": 0,
                "all_l2_bytes": 0, "entering_l2_bytes": 0, "leaving_l2_bytes": 0,
            },
        )
        l3 = n_samples * SAMPLING_RATE * L3_BYTES_PER_PACKET
        l2 = n_samples * SAMPLING_RATE * L2_BYTES_PER_PACKET
        sw_sum["all_samples"] += n_samples
        sw_sum["all_l3_bytes"] += l3
        sw_sum["all_l2_bytes"] += l2
        sw_sum[f"{kind}_samples"] += n_samples
        sw_sum[f"{kind}_l3_bytes"] += l3
        sw_sum[f"{kind}_l2_bytes"] += l2

        batches: list[int] = []
        rem = n_samples
        while rem > 0:
            b = min(SAMPLES_PER_DATAGRAM, rem)
            batches.append(b)
            rem -= b

        stream_jobs.append({
            "exporter": exporter,
            "in_if": st["in_if"],
            "out_if": st["out_if"],
            "raw_hdr": raw_hdr,
            "batches": batches,
        })

    # Spread each stream evenly across the total timeline using fractional scheduling
    # so 50-datagram streams (S3) and 100-datagram streams (S1, S2) all start at t=0 and end at t=end.
    max_batches = max(len(j["batches"]) for j in stream_jobs)
    scheduled: list[tuple[float, dict[str, Any], int]] = []
    for s_idx, job in enumerate(stream_jobs):
        n_b = len(job["batches"])
        for b_idx, batch_size in enumerate(job["batches"]):
            pos = (b_idx / max(1, n_b - 1)) if n_b > 1 else 0.5
            scheduled.append((pos * max_batches + s_idx * 1e-4, job, batch_size))
    scheduled.sort(key=lambda item: item[0])

    for _, job, batch in scheduled:
        exporter = job["exporter"]
        encoded_samples = []
        for _ in range(batch):
            sample_seq[exporter] += 1
            encoded_samples.append(
                build_flow_sample(sample_seq[exporter], job["in_if"], job["out_if"], job["raw_hdr"])
            )
        dgram_seq[exporter] += 1
        uptime_ms = 600_000 + int((time.monotonic() - t0) * 1000)
        pkt = build_sflow_datagram(exporter, dgram_seq[exporter], uptime_ms, encoded_samples)
        sock.sendto(pkt, (args.host, args.port))
        total_datagrams += 1
        total_samples += batch
        if args.delay_ms > 0:
            time.sleep(args.delay_ms / 1000.0)

    end_ts = int(time.time())
    sock.close()

    # Fixed historical window enclosing the full burst on exact 60-second UTC boundaries.
    # Ending at least 2 full minutes after end_ts ensures every bucket is completed (never live partial tail).
    fixed_end = ((end_ts // 60) + 2) * 60
    fixed_start = fixed_end - 600  # Exact 10-minute (600s) window

    manifest = {
        "send_start_ts": start_ts,
        "send_end_ts": end_ts,
        "fixed_start_ts": fixed_start,
        "fixed_end_ts": fixed_end,
        "fixed_window_seconds": fixed_end - fixed_start,
        "sampling_rate": SAMPLING_RATE,
        "l3_bytes_per_packet": L3_BYTES_PER_PACKET,
        "l2_bytes_per_packet": L2_BYTES_PER_PACKET,
        "total_datagrams": total_datagrams,
        "total_samples": total_samples,
        "switches": summary,
        "steady_s4": {
            "exporter": "192.0.2.14",
            "l2_bps_per_port": 20_000_000.0,
            "l2_bps_total": 60_000_000.0,
            "l3_bps_per_port": 20_000_000.0 * L3_BYTES_PER_PACKET / L2_BYTES_PER_PACKET,
            "l3_bps_total": 60_000_000.0 * L3_BYTES_PER_PACKET / L2_BYTES_PER_PACKET,
        },
    }
    if args.manifest:
        with open(args.manifest, "w", encoding="utf-8") as fh:
            json.dump(manifest, fh, indent=2)

    print(
        f"Sent {total_datagrams} sFlow v5 datagrams ({total_samples} flow samples) "
        f"to {args.host}:{args.port} in {end_ts - start_ts}s; "
        f"fixed window [{fixed_start}, {fixed_end}]"
    )
    for sw, stats in sorted(summary.items()):
        print(
            f"  {sw}: all={stats['all_l3_bytes']:,} L3B ({stats['all_samples']} samples), "
            f"entering={stats['entering_l3_bytes']:,} L3B, leaving={stats['leaving_l3_bytes']:,} L3B"
        )
    return 0


if __name__ == "__main__":
    sys.exit(main())
