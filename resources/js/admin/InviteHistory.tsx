import { InvitationTree } from 'bwh-auth';
import { useState } from 'react';

import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { apiRequest } from '@/lib/apiClient';
import { formatDateTime } from '@/lib/dateHelpers';

interface Member {
  id: number;
  label: string;
  parent: number | null;
  source: string | null;
  admitted_at: string | null;
}

interface Redemption {
  id: number;
  label: string;
  season: string;
  source: 'legacy' | 'provider';
  recorded_at: string | null;
}

interface HistoryPage {
  records: Redemption[];
  more: boolean;
}

type Report = { kind: 'tree'; members: Member[] } | { kind: 'redemptions'; page: number; data: HistoryPage };

interface InviteHistoryProps {
  providerApplicationsUrl: string;
}

export function InviteHistory({ providerApplicationsUrl }: InviteHistoryProps) {
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);

  async function show(kind: Report['kind'], page = 1) {
    setLoading(true);
    setError(null);
    setReport(null);
    try {
      if (kind === 'tree') {
        const { members } = await apiRequest<{ members: Member[] }>('/api/admin/invites/tree');
        setReport({ kind, members });
      } else {
        const data = await apiRequest<HistoryPage>(`/api/admin/invites/redemptions?page=${page}`);
        setReport({ kind, page, data });
      }
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'Unable to read invitation history.');
    } finally {
      setLoading(false);
    }
  }

  return (
    <section className="mb-6 space-y-3 rounded-lg border p-4" aria-label="Invitation reports">
      <div className="flex flex-wrap items-center gap-2">
        <Button variant="outline" disabled={loading} onClick={() => void show('tree')}>Invitation tree</Button>
        <Button variant="outline" disabled={loading} onClick={() => void show('redemptions')}>Redemption history</Button>
        {report && <Button variant="ghost" onClick={() => setReport(null)}>Hide report</Button>}
      </div>
      <p className="text-muted-foreground text-sm">
        Only provider administrators can change <a className="underline" href={providerApplicationsUrl}>invitation permissions and limits</a>.
      </p>
      {loading && <p role="status">Loading history…</p>}
      {error && <p role="alert" className="text-destructive">{error}</p>}
      {report?.kind === 'tree' && (
        <>
          <p className="text-sm">
            First admission determines who invited each member. Season codes created here have no owner.
            Members with no recorded inviter here appear at the top level.
          </p>
          <div className="max-h-96 overflow-auto text-sm leading-7 [&_input]:rounded [&_input]:border [&_input]:px-2">
            <InvitationTree members={report.members} details={member => member.admitted_at && (
              <small className="text-muted-foreground"> · {member.source} · {formatDateTime(member.admitted_at)}</small>
            )} />
          </div>
        </>
      )}
      {report?.kind === 'redemptions' && (
        <>
          <p className="text-sm">Season redemptions include archived and revoked codes. Legacy dates can reflect when membership was recorded.</p>
          {report.data.records.length === 0 ? <p>No redemptions on this page.</p> : (
            <div className="max-h-96 overflow-auto rounded-md border">
              <Table>
                <TableHeader><TableRow>
                  <TableHead>Member</TableHead>
                  <TableHead>Season</TableHead>
                  <TableHead>Code source</TableHead>
                  <TableHead>Recorded</TableHead>
                </TableRow></TableHeader>
                <TableBody>
                  {report.data.records.map(row => (
                    <TableRow key={`${row.source}-${row.id}`}>
                      <TableCell><bdi>{row.label}</bdi></TableCell>
                      <TableCell>{row.season}</TableCell>
                      <TableCell>{row.source === 'legacy' ? 'Legacy' : 'Provider'}</TableCell>
                      <TableCell>{row.recorded_at ? formatDateTime(row.recorded_at) : 'Unknown'}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}
          <div className="flex items-center gap-3 text-sm">
            <Button variant="outline" size="sm" disabled={report.page === 1} onClick={() => void show('redemptions', report.page - 1)}>Previous</Button>
            <span>Page {report.page}</span>
            <Button variant="outline" size="sm" disabled={!report.data.more} onClick={() => void show('redemptions', report.page + 1)}>Next</Button>
          </div>
        </>
      )}
    </section>
  );
}
