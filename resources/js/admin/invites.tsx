import '../bootstrap';

import { Archive, Pencil, Plus, RotateCcw } from 'lucide-react';
import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';

import MainTitle from '@/components/MainTitle';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table';
import { apiRequest } from '@/lib/apiClient';
import { formatDateTime } from '@/lib/dateHelpers';
import { readPageData } from '@/lib/pageData';

interface Season {
  id: number;
  pass_name: string;
  pass_year: number;
}

interface InviteCode {
  id: number;
  // 'provider': a code at the identity provider, whose text is shown only when it is created.
  source: 'local' | 'provider';
  season_id: number | null;
  season?: Season | null;
  invite_code: string;
  label?: string | null;
  max_number_of_uses: number;
  usage_count: number;
  status?: 'active' | 'revoked' | 'expired' | 'used_up';
  expires_at?: string | null;
  deleted_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

interface AdminInvitesData {
  inviteCodes: InviteCode[];
  seasons: Season[];
  // Season codes live at the identity provider (docs/season-codes.md).
  atProvider: boolean;
  providerError: string | null;
}

function statusBadge(code: InviteCode) {
  if (code.source === 'provider') {
    switch (code.status) {
      case 'revoked':
        return <Badge variant="secondary">Revoked</Badge>;
      case 'expired':
        return <Badge variant="secondary">Expired</Badge>;
      case 'used_up':
        return <Badge variant="destructive">Exhausted</Badge>;
      default:
        return <Badge variant="default">Active</Badge>;
    }
  }
  if (code.deleted_at) {
    return <Badge variant="secondary">Archived</Badge>;
  }
  return code.usage_count >= code.max_number_of_uses ? (
    <Badge variant="destructive">Exhausted</Badge>
  ) : (
    <Badge variant="default">Active</Badge>
  );
}

interface AdminInvitesProps {
  initialData: AdminInvitesData;
}

function AdminInvites({ initialData }: AdminInvitesProps) {
  
  const [inviteCodes, setInviteCodes] = useState<InviteCode[]>(initialData.inviteCodes);
  const seasons = initialData.seasons;
  const atProvider = initialData.atProvider;
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(initialData.providerError);
  // The text of a code just created at the provider: shown once, then never again.
  const [createdCode, setCreatedCode] = useState<string | null>(null);
  const [includeArchived, setIncludeArchived] = useState(false);
  
  // Modal states
  const [createModalOpen, setCreateModalOpen] = useState(false);
  const [editModalOpen, setEditModalOpen] = useState(false);
  const [archiveModalOpen, setArchiveModalOpen] = useState(false);
  const [selectedCode, setSelectedCode] = useState<InviteCode | null>(null);
  
  // Form states
  const [formSeasonId, setFormSeasonId] = useState<string>('');
  const [formInviteCode, setFormInviteCode] = useState('');
  const [formMaxUses, setFormMaxUses] = useState('1');
  const [formSubmitting, setFormSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  const fetchInviteCodes = async (archived = includeArchived) => {
    try {
      setLoading(true);
      const data = await apiRequest<InviteCode[]>(`/api/admin/invites/list?include_archived=${archived}`, {
        errorMessage: 'Failed to fetch invite codes',
      });

      setInviteCodes(data);
      setError(null);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'An error occurred');
    } finally {
      setLoading(false);
    }
  };

  const handleCreate = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!formSeasonId) {
      setFormError('Please select a season.');
      return;
    }
    setFormSubmitting(true);
    setFormError(null);
    
    try {
      const created = await apiRequest<InviteCode>('/api/admin/invites', {
        method: 'POST',
        json: {
          season_id: parseInt(formSeasonId, 10),
          invite_code: atProvider && formInviteCode.trim() === '' ? null : formInviteCode,
          max_number_of_uses: parseInt(formMaxUses, 10),
        },
        errorMessage: 'Failed to create invite code',
      });

      setCreateModalOpen(false);
      if (created.source === 'provider') {
        setCreatedCode(created.invite_code);
      }
      setFormSeasonId('');
      setFormInviteCode('');
      setFormMaxUses('1');
      void fetchInviteCodes();
    } catch (err) {
      setFormError(err instanceof Error ? err.message : 'An error occurred');
    } finally {
      setFormSubmitting(false);
    }
  };

  const handleEdit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!selectedCode) return;
    if (!formSeasonId) {
      setFormError('Please select a season.');
      return;
    }
    
    setFormSubmitting(true);
    setFormError(null);
    
    try {
      await apiRequest<void>(`/api/admin/invites/${selectedCode.id}`, {
        method: 'PUT',
        json: {
          season_id: parseInt(formSeasonId, 10),
          invite_code: formInviteCode,
          max_number_of_uses: parseInt(formMaxUses, 10),
        },
        errorMessage: 'Failed to update invite code',
      });

      setEditModalOpen(false);
      setSelectedCode(null);
      void fetchInviteCodes();
    } catch (err) {
      setFormError(err instanceof Error ? err.message : 'An error occurred');
    } finally {
      setFormSubmitting(false);
    }
  };

  const handleArchive = async () => {
    if (!selectedCode) return;
    
    setFormSubmitting(true);
    setFormError(null);
    
    try {
      if (selectedCode.source === 'provider') {
        await apiRequest<void>(`/api/admin/invites/provider/${selectedCode.id}/revoke`, {
          method: 'POST',
          errorMessage: 'Failed to revoke invite code',
        });
      } else {
        await apiRequest<void>(`/api/admin/invites/${selectedCode.id}`, {
          method: 'DELETE',
          errorMessage: 'Failed to archive invite code',
        });
      }

      setArchiveModalOpen(false);
      setSelectedCode(null);
      void fetchInviteCodes();
    } catch (err) {
      setFormError(err instanceof Error ? err.message : 'An error occurred');
    } finally {
      setFormSubmitting(false);
    }
  };

  const handleRestore = async (code: InviteCode) => {
    try {
      await apiRequest<void>(`/api/admin/invites/${code.id}/restore`, {
        method: 'POST',
        errorMessage: 'Failed to restore invite code',
      });

      void fetchInviteCodes();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'An error occurred');
    }
  };

  const openEditModal = (code: InviteCode) => {
    setSelectedCode(code);
    setFormSeasonId(code.season_id?.toString() ?? '');
    setFormInviteCode(code.invite_code);
    setFormMaxUses(code.max_number_of_uses.toString());
    setFormError(null);
    setEditModalOpen(true);
  };

  const openArchiveModal = (code: InviteCode) => {
    setSelectedCode(code);
    setFormError(null);
    setArchiveModalOpen(true);
  };

  const openCreateModal = () => {
    setFormSeasonId('');
    setFormInviteCode('');
    setFormMaxUses('1');
    setFormError(null);
    setCreateModalOpen(true);
  };

  return (
    <div className="max-w-6xl mx-auto px-4 py-8">
      <div className="flex items-center justify-between mb-8">
        <div>
          <MainTitle>Season Invite Codes</MainTitle>
          <p className="text-muted-foreground mt-2">
            Manage invite codes that grant access to specific seasons.
            {atProvider && ' New codes are kept by the identity provider, which admits whoever redeems one.'}
          </p>
        </div>
        <Button onClick={openCreateModal}>
          <Plus className="w-4 h-4 mr-2" />
          Create Invite Code
        </Button>
      </div>

      <div className="mb-4 flex items-center gap-2">
        <input
          type="checkbox"
          id="includeArchived"
          checked={includeArchived}
          onChange={(e) => {
            setIncludeArchived(e.target.checked);
            void fetchInviteCodes(e.target.checked);
          }}
          className="h-4 w-4 rounded border-gray-300"
        />
        <label htmlFor="includeArchived" className="text-sm">
          {atProvider ? 'Show archived and revoked codes' : 'Show archived codes'}
        </label>
      </div>

      {error && (
        <div className="mb-4 p-4 bg-destructive/10 border border-destructive rounded-lg text-destructive">
          {error}
        </div>
      )}

      {loading ? (
        <div className="text-center py-8">Loading...</div>
      ) : (
        <div className="border rounded-lg">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Season</TableHead>
                <TableHead>Code</TableHead>
                <TableHead>Max Uses</TableHead>
                <TableHead>Current Uses</TableHead>
                <TableHead>Status</TableHead>
                <TableHead>Created</TableHead>
                <TableHead className="text-right">Actions</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {inviteCodes.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={7} className="text-center py-8 text-muted-foreground">
                    No invite codes found.
                  </TableCell>
                </TableRow>
              ) : (
                inviteCodes.map((code) => (
                  <TableRow key={`${code.source}-${code.id}`} className={code.deleted_at ? 'opacity-60' : ''}>
                    <TableCell>
                      {code.season ? `${code.season.pass_name} ${code.season.pass_year}` : 'Unknown'}
                    </TableCell>
                    <TableCell className="font-mono">
                      {code.invite_code}
                      {atProvider && code.source === 'local' && (
                        <Badge variant="outline" className="ml-2 font-sans">Legacy</Badge>
                      )}
                    </TableCell>
                    <TableCell>{code.max_number_of_uses}</TableCell>
                    <TableCell>{code.usage_count}</TableCell>
                    <TableCell>{statusBadge(code)}</TableCell>
                    <TableCell>
                      {code.created_at ? formatDateTime(code.created_at) : ''}
                    </TableCell>
                    <TableCell className="text-right">
                      <div className="flex items-center justify-end gap-2">
                        {code.source === 'provider' || atProvider ? (
                          !code.deleted_at && (
                            <Button
                              variant="outline"
                              size="sm"
                              title={code.source === 'provider' ? 'Revoke' : 'Archive'}
                              onClick={() => openArchiveModal(code)}
                            >
                              <Archive className="w-4 h-4" />
                            </Button>
                          )
                        ) : code.deleted_at ? (
                          <Button
                            variant="outline"
                            size="sm"
                            onClick={() => handleRestore(code)}
                          >
                            <RotateCcw className="w-4 h-4 mr-1" />
                            Restore
                          </Button>
                        ) : (
                          <>
                            <Button
                              variant="outline"
                              size="sm"
                              onClick={() => openEditModal(code)}
                            >
                              <Pencil className="w-4 h-4" />
                            </Button>
                            <Button
                              variant="outline"
                              size="sm"
                              onClick={() => openArchiveModal(code)}
                            >
                              <Archive className="w-4 h-4" />
                            </Button>
                          </>
                        )}
                      </div>
                    </TableCell>
                  </TableRow>
                ))
              )}
            </TableBody>
          </Table>
        </div>
      )}

      {/* Create Modal */}
      <Dialog open={createModalOpen} onOpenChange={setCreateModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Create Season Invite Code</DialogTitle>
            <DialogDescription>
              {atProvider
                ? 'People who redeem it are admitted and given the season. You see its text once, after creating it.'
                : 'Create a new invite code for user registration and season access.'}
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleCreate}>
            <div className="space-y-4 py-4">
              {formError && (
                <div className="p-3 bg-destructive/10 border border-destructive rounded text-destructive text-sm">
                  {formError}
                </div>
              )}
              <div className="space-y-2">
                <Label>Target Season</Label>
                <Select value={formSeasonId} onValueChange={setFormSeasonId}>
                  <SelectTrigger>
                    <SelectValue placeholder="Select a season" />
                  </SelectTrigger>
                  <SelectContent>
                    {seasons.map((season) => (
                      <SelectItem key={season.id} value={season.id.toString()}>
                        {season.pass_name} {season.pass_year}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label htmlFor="create-invite-code">Invite Code</Label>
                <Input
                  id="create-invite-code"
                  value={formInviteCode}
                  onChange={(e) => setFormInviteCode(e.target.value)}
                  placeholder={atProvider ? 'Leave blank to generate one' : 'WELCOME2026'}
                  required={!atProvider}
                  maxLength={atProvider ? 64 : 255}
                />
                {atProvider && (
                  <p className="text-xs text-muted-foreground">6 to 32 letters and digits; dashes and spaces are ignored.</p>
                )}
              </div>
              <div className="space-y-2">
                <Label htmlFor="create-max-uses">Maximum Uses</Label>
                <Input
                  id="create-max-uses"
                  type="number"
                  value={formMaxUses}
                  onChange={(e) => setFormMaxUses(e.target.value)}
                  min="1"
                  required
                />
              </div>
            </div>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setCreateModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={formSubmitting}>
                {formSubmitting ? 'Creating...' : 'Create'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Edit Modal */}
      <Dialog open={editModalOpen} onOpenChange={setEditModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Edit Invite Code</DialogTitle>
            <DialogDescription>
              Update the invite code details.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleEdit}>
            <div className="space-y-4 py-4">
              {formError && (
                <div className="p-3 bg-destructive/10 border border-destructive rounded text-destructive text-sm">
                  {formError}
                </div>
              )}
              <div className="space-y-2">
                <Label>Target Season</Label>
                <Select value={formSeasonId} onValueChange={setFormSeasonId}>
                  <SelectTrigger>
                    <SelectValue placeholder="Select a season" />
                  </SelectTrigger>
                  <SelectContent>
                    {seasons.map((season) => (
                      <SelectItem key={season.id} value={season.id.toString()}>
                        {season.pass_name} {season.pass_year}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label htmlFor="edit-invite-code">Invite Code</Label>
                <Input
                  id="edit-invite-code"
                  value={formInviteCode}
                  onChange={(e) => setFormInviteCode(e.target.value)}
                  required
                  maxLength={255}
                />
              </div>
              <div className="space-y-2">
                <Label htmlFor="edit-max-uses">Maximum Uses</Label>
                <Input
                  id="edit-max-uses"
                  type="number"
                  value={formMaxUses}
                  onChange={(e) => setFormMaxUses(e.target.value)}
                  min="1"
                  required
                />
              </div>
            </div>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setEditModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={formSubmitting}>
                {formSubmitting ? 'Saving...' : 'Save Changes'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Archive Confirmation Modal */}
      <Dialog open={archiveModalOpen} onOpenChange={setArchiveModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{selectedCode?.source === 'provider' ? 'Revoke Invite Code' : 'Archive Invite Code'}</DialogTitle>
            <DialogDescription>
              {selectedCode?.source === 'provider'
                ? `Revoke the invite code "${selectedCode.invite_code}"? Nobody can redeem it afterwards. People who already did keep the season. This can't be undone.`
                : `Are you sure you want to archive the invite code "${selectedCode?.invite_code ?? ''}"? This will prevent new users from using it, but it can be restored later.`}
            </DialogDescription>
          </DialogHeader>
          {formError && (
            <div className="p-3 bg-destructive/10 border border-destructive rounded text-destructive text-sm">
              {formError}
            </div>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setArchiveModalOpen(false)}>
              Cancel
            </Button>
            <Button
              type="button"
              variant="destructive"
              onClick={handleArchive}
              disabled={formSubmitting}
            >
              {selectedCode?.source === 'provider'
                ? formSubmitting ? 'Revoking...' : 'Revoke'
                : formSubmitting ? 'Archiving...' : 'Archive'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* The code just created at the provider, shown once */}
      <Dialog open={createdCode !== null} onOpenChange={(open) => !open && setCreatedCode(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Invite code created</DialogTitle>
            <DialogDescription>
              Copy it now: the identity provider keeps only a fingerprint of it, so it can't be shown again.
            </DialogDescription>
          </DialogHeader>
          <p className="rounded-md border bg-muted p-4 text-center font-mono text-lg">{createdCode}</p>
          <DialogFooter>
            <Button type="button" onClick={() => setCreatedCode(null)}>
              Done
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

const adminInvitesElement = document.getElementById('admin-invites');
if (adminInvitesElement) {
  createRoot(adminInvitesElement).render(<AdminInvites initialData={readPageData<AdminInvitesData>()} />);
}
