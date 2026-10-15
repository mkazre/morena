// Shapes returned by the Morena API (only the fields the app uses).
export type Lead = {
  id: number; name: string; phone: string | null; email: string | null; interest: string | null; source_label: string; agent: string | null;
  status: string; created_at: string; score: number; marketing_consent: boolean; last_contacted_at: string | null;
};

export type Deal = {
  id: number; property: string; value: number; stage: string | null; stage_id: number | null; status: string; agent: string | null;
  commission: number | null; my_commission: number | null; expected_close_date: string | null; days_in_stage: number | null; created_at: string;
};

export type TaskUpdate = { kind: 'comment' | 'submitted' | 'sent_back' | 'closed' | 'reopened'; body: string | null; by: string | null; at: string };

export type Task = {
  id: number; title: string; notes: string | null; priority: 'low' | 'normal' | 'high'; due_at: string | null; done: boolean;
  overdue: boolean; assignee: string | null; related: { type: string; label: string; url: string } | null;
  // Given-to-someone review loop: open → submitted (they replied "done") → closed by the giver.
  status: 'open' | 'submitted' | 'closed'; delegated: boolean; given_by: string | null; created_at: string;
  submitted_at: string | null; completed_at: string | null; updates: TaskUpdate[];
  can_submit: boolean; can_review: boolean; can_reopen: boolean; can_edit: boolean;
};

export type Client = {
  id: number; name: string; type: 'individual' | 'company' | 'trust'; id_number: string | null; phone: string | null; email: string | null;
  area: string | null; date_of_birth: string | null; groups: string[]; source: string; source_label: string; marketing_consent: boolean;
  is_active: boolean; opted_out_at: string | null; can_market: boolean; properties_count: number; last_contacted_at: string | null; interest: string | null;
};

export const CLIENT_GROUPS: Record<string, string> = { buyer: 'Buyers', seller: 'Sellers', investor: 'Investors', landlord: 'Landlords', tenant: 'Tenants', prospect: 'Prospects' };

export type Appointment = {
  id: number; type: string; title: string; status: string; starts_at: string; ends_at: string; location: string | null;
  agent: string | null; attendee_name: string | null; attendee_phone: string | null; notes: string | null;
};
