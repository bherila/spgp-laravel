import { fireEvent, render, screen } from '@testing-library/react';
import React from 'react';

import { InviteHistory } from '@/admin/InviteHistory';

import { mockJsonResponse } from '../helpers/http';

it('loads the tree on demand and clears the report when hidden', async () => {
  globalThis.fetch = jest.fn().mockResolvedValue(mockJsonResponse({ members: [
    { id: 1, label: 'Alex', parent: null, source: 'invitation', admitted_at: '2026-09-01T10:00:00+00:00' },
    { id: 2, label: 'Taylor', parent: 1, source: 'code', admitted_at: '2026-10-01T10:00:00+00:00' },
  ] }));
  render(<InviteHistory providerApplicationsUrl="/auth/admin/applications" />);
  expect(screen.getByRole('link', { name: 'invitation permissions and limits' })).toHaveAttribute('href', '/auth/admin/applications');
  expect(globalThis.fetch).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Invitation tree' }));
  expect(await screen.findByText('Taylor')).toBeInTheDocument();
  expect(screen.getByText(/1 invited directly/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Hide report' }));
  expect(screen.queryByText('Taylor')).not.toBeInTheDocument();
});

it('keeps redemption history usable when admissions fail and handles paging', async () => {
  globalThis.fetch = jest.fn()
    .mockResolvedValueOnce(mockJsonResponse({ message: 'No tree available' }, 503))
    .mockResolvedValueOnce(mockJsonResponse({ records: [
      { id: 1, label: 'Alex', season: 'Example 2027', source: 'legacy', recorded_at: null },
    ], more: true }))
    .mockResolvedValueOnce(mockJsonResponse({ records: [], more: false }));
  render(<InviteHistory providerApplicationsUrl="/auth/admin/applications" />);
  fireEvent.click(screen.getByRole('button', { name: 'Invitation tree' }));
  expect(await screen.findByRole('alert')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Redemption history' }));
  expect(await screen.findByText('Example 2027')).toBeInTheDocument();
  expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Next' }));
  expect(await screen.findByText('Page 2')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Next' })).toBeDisabled();
  expect(globalThis.fetch).toHaveBeenLastCalledWith('/api/admin/invites/redemptions?page=2', expect.anything());
});
