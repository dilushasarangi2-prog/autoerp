/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/apiError';
import { EmployeeForm } from './EmployeeForm';

describe('EmployeeForm', () => {
    it('submits the visible contact drafts and leaves removed records out', () => {
        const submit = vi.fn().mockResolvedValue(undefined);
        render(<EmployeeForm submitting={false} error={null} onDirty={vi.fn()} onCancel={vi.fn()} onSubmit={submit} />);
        fireEvent.change(screen.getByLabelText('First name'), { target: { value: 'Example' } });
        fireEvent.click(screen.getByRole('tab', { name: 'Contacts' }));
        fireEvent.click(screen.getByRole('button', { name: 'Add contact' }));
        const firstContact = screen.getByRole('group', { name: 'Contact 1' });
        expect(within(firstContact).getByRole('textbox', { name: 'Contact name' })).toHaveFocus();
        fireEvent.change(within(firstContact).getByRole('textbox', { name: 'Contact name' }), { target: { value: 'Removed contact' } });
        fireEvent.click(screen.getByRole('button', { name: 'Add contact' }));
        const secondContact = screen.getByRole('group', { name: 'Contact 2' });
        fireEvent.change(within(secondContact).getByRole('textbox', { name: 'Contact name' }), { target: { value: 'Kept contact' } });
        fireEvent.click(within(firstContact).getByRole('button', { name: 'Remove contact 1' }));
        fireEvent.click(screen.getByRole('button', { name: 'Create employee' }));

        expect(submit).toHaveBeenCalledOnce();
        expect(submit).toHaveBeenCalledWith(expect.objectContaining({ first_name: 'Example' }), expect.objectContaining({
            contacts: [expect.objectContaining({ contact_name: 'Kept contact' })],
        }));
    });

    it('opens the section named by the API and associates the nested field error', () => {
        const props = { submitting: false, onDirty: vi.fn(), onCancel: vi.fn(), onSubmit: vi.fn() };
        const { rerender } = render(<EmployeeForm {...props} error={null} />);
        fireEvent.click(screen.getByRole('tab', { name: 'Contacts' }));
        fireEvent.click(screen.getByRole('button', { name: 'Add contact' }));
        fireEvent.click(screen.getByRole('tab', { name: 'Review' }));
        rerender(<EmployeeForm {...props} error={new ApiError('Check the employee details.', 422, null, null, { 'contacts.0.contact_name': ['Enter a contact name.'] })} />);
        expect(screen.getByRole('tabpanel', { name: 'Contacts' })).toBeVisible();
        expect(screen.getByRole('textbox', { name: 'Contact name' })).toHaveAccessibleDescription('Enter a contact name.');
        fireEvent.change(screen.getByRole('textbox', { name: 'Contact name' }), { target: { value: 'Emergency contact' } });
        expect(screen.getByRole('textbox', { name: 'Contact name' })).toHaveAttribute('aria-invalid', 'false');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();

        rerender(<EmployeeForm {...props} error={new ApiError('Check the employee details.', 422, null, null, { 'employee.first_name': ['Enter a first name.'] })} />);
        expect(screen.getByRole('tabpanel', { name: 'Profile' })).toBeVisible();
        expect(screen.getByLabelText('First name')).toHaveAccessibleDescription('Enter a first name.');
    });
});
