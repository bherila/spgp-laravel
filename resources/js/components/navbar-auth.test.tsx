import { fireEvent, render, screen } from '@testing-library/react';

import Navbar from './navbar';

it('links account settings to the identity provider and renders no local credential dialog', () => {
  const originalMatchMedia = Object.getOwnPropertyDescriptor(window, 'matchMedia');
  Object.defineProperty(window, 'matchMedia', {
    configurable: true,
    value: jest.fn(() => ({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() })),
  });
  const originalFetch = globalThis.fetch;
  globalThis.fetch = jest.fn();

  try {
    render(<Navbar authenticated isAdmin={false} accountSettingsUrl='https://app.example.test/auth/settings' directoryUrl='https://app.example.test/identity/admin/users' />);
    fireEvent.click(screen.getByRole('button', { name: 'Account' }));
    expect(screen.getByRole('link', { name: 'Account Settings' })).toHaveAttribute('href', 'https://app.example.test/auth/settings');
    expect(screen.queryByRole('button', { name: 'Account Settings' })).not.toBeInTheDocument();
    expect(screen.queryByText('Manage your password and passkeys.')).not.toBeInTheDocument();
    expect(globalThis.fetch).not.toHaveBeenCalled();
  } finally {
    globalThis.fetch = originalFetch;
    if (originalMatchMedia) Object.defineProperty(window, 'matchMedia', originalMatchMedia);
    else Reflect.deleteProperty(window, 'matchMedia');
  }
});

it('links Users to the identity provider directory it is given', () => {
  const originalMatchMedia = Object.getOwnPropertyDescriptor(window, 'matchMedia');
  Object.defineProperty(window, 'matchMedia', {
    configurable: true,
    value: jest.fn(() => ({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() })),
  });

  try {
    render(<Navbar authenticated isAdmin accountSettingsUrl='https://app.example.test/identity/settings' directoryUrl='https://app.example.test/identity/admin/users' />);
    fireEvent.click(screen.getAllByRole('button', { name: /Admin/ })[0]!);
    for (const link of screen.getAllByRole('link', { name: 'Users' })) {
      expect(link).toHaveAttribute('href', 'https://app.example.test/identity/admin/users');
    }
  } finally {
    if (originalMatchMedia) Object.defineProperty(window, 'matchMedia', originalMatchMedia);
    else Reflect.deleteProperty(window, 'matchMedia');
  }
});
