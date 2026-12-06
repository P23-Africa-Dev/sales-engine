import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { describe, expect, it, vi } from "vitest";
import { RecentActivityPanel } from "./recent-activity-panel";
import type { RecentActivityBrief } from "@/lib/api/sales-engine";

function renderPanel(load: () => Promise<RecentActivityBrief>) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <RecentActivityPanel recordKey={["opportunity", 1]} load={load} />
    </QueryClientProvider>
  );
}

describe("RecentActivityPanel", () => {
  it("shows each dated point with its source link", async () => {
    renderPanel(async () => ({
      status: "found",
      generated_at: "2026-12-06T10:00:00Z",
      points: [
        { date: "2026-12-03", text: "Opened a new distribution warehouse in Kano.", source: "BusinessDay", url: "https://businessday.ng/k" },
      ],
    }));

    expect(await screen.findByText(/Opened a new distribution warehouse in Kano\./)).toBeTruthy();
    const link = screen.getByRole("link", { name: /BusinessDay/ });
    expect(link.getAttribute("href")).toBe("https://businessday.ng/k");
  });

  it("says plainly when nothing happened", async () => {
    renderPanel(async () => ({ status: "none", generated_at: "", points: [] }));

    expect(await screen.findByText("No recent activity found in the last 30 days.")).toBeTruthy();
  });

  it("offers a retry when the searches couldn't run", async () => {
    const load = vi
      .fn<() => Promise<RecentActivityBrief>>()
      .mockResolvedValueOnce({ status: "unavailable", generated_at: "", points: [] })
      .mockResolvedValueOnce({ status: "none", generated_at: "", points: [] });
    renderPanel(load);

    fireEvent.click(await screen.findByRole("button", { name: "Try again" }));

    await waitFor(() => expect(screen.getByText("No recent activity found in the last 30 days.")).toBeTruthy());
    expect(load).toHaveBeenCalledTimes(2);
  });
});
