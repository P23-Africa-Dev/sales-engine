"use client";

import { useQuery } from "@tanstack/react-query";
import { ExternalLink, Loader2 } from "lucide-react";
import type { RecentActivityBrief } from "@/lib/api/sales-engine";

type RecentActivityPanelProps = {
  /** Stable cache key, e.g. ["opportunity", 12]. */
  recordKey: readonly (string | number)[];
  load: () => Promise<RecentActivityBrief>;
  /** Dark detail panels (social listening) vs white cards. */
  tone?: "light" | "dark";
};

function formatDate(date: string | null): string {
  if (!date) return "";
  const parsed = new Date(`${date}T00:00:00`);
  return Number.isNaN(parsed.getTime())
    ? date
    : parsed.toLocaleDateString(undefined, { day: "numeric", month: "short" });
}

/**
 * "Recent activity": what happened at this company in the last 30 days, each point with
 * its source. Loaded when the record is opened; the server caches it for a week.
 */
export function RecentActivityPanel({ recordKey, load, tone = "light" }: RecentActivityPanelProps) {
  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ["sales-engine", "recent-activity", ...recordKey],
    queryFn: load,
    staleTime: 60 * 60 * 1000,
    retry: false,
  });

  const muted = tone === "dark" ? "text-white/60" : "text-gray-500";
  const text = tone === "dark" ? "text-white/90" : "text-[#09232d]";
  const link = tone === "dark" ? "text-[#8dec66]" : "text-sky-700";

  return (
    <div className="space-y-1.5">
      <p className={`text-[11px] font-semibold uppercase ${tone === "dark" ? "text-white/50" : "text-gray-400"}`}>
        Recent activity · last 30 days
      </p>
      {isLoading ? (
        <p role="status" className={`flex items-center gap-1.5 text-[12px] ${muted}`}>
          <Loader2 size={12} className="animate-spin" /> Checking the last 30 days…
        </p>
      ) : isError || data?.status === "unavailable" ? (
        <p className={`text-[12px] ${muted}`}>
          We couldn&apos;t check recent news just now.{" "}
          <button
            type="button"
            onClick={() => void refetch()}
            disabled={isFetching}
            className={`font-medium underline underline-offset-2 cursor-pointer ${link}`}
          >
            Try again
          </button>
        </p>
      ) : !data || data.points.length === 0 ? (
        <p className={`text-[12px] ${muted}`}>No recent activity found in the last 30 days.</p>
      ) : (
        <ul className="space-y-1.5">
          {data.points.map((point) => (
            <li key={point.url} className={`text-[12px] leading-[17px] ${text}`}>
              {point.date && <span className="font-semibold">{formatDate(point.date)}: </span>}
              {point.text}{" "}
              <a
                href={point.url}
                target="_blank"
                rel="noreferrer"
                className={`inline-flex items-center gap-0.5 whitespace-nowrap hover:underline ${link}`}
              >
                {point.source} <ExternalLink size={11} />
              </a>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
